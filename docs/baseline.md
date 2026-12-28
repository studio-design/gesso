# Violation baseline

Adopting contract testing on an existing API usually fails at the first run:
hundreds of known spec/implementation mismatches, all failing at once. The
violation baseline converts that into a one-PR adoption, the same way PHPStan
and Psalm baselines work: record today's violations in a committed file, keep
CI green, and fail only on **new** violations. The debt stays enumerated in
one reviewable file and can be ratcheted down entry by entry.

Its counterpart for *untested* responses is the
[coverage baseline](coverage-baseline.md), and the
[enum binding baseline](enum-drift.md#binding-baseline) records which enum binds
to which component. `GESSO_BASELINE_GENERATE` regenerates whichever of the
three is configured: the enum binding baseline at bootstrap, the other two at
the end of the run (or by `gesso coverage:merge`). The
[Laravel rule baseline](laravel-rule-parity.md#baseline) is separate: only
`GESSO_BASELINE_GENERATE=1 php artisan gesso:rules` writes it.

A baselined violation passes the test, but it does not cover the response: a
response with no passing observation is `violated` in the
[coverage report](coverage.md).

## Quick start

1. Point the PHPUnit extension at a baseline file in the root `gesso.php`
   (registered with
   `<bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>`):

   ```php
   return [
       'spec' => ['base_path' => 'openapi/bundled'],
       'baseline' => ['violations' => 'gesso-baseline.json'],
   ];
   ```

2. Generate the baseline (full suite, no `--filter`):

   ```bash
   GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit
   ```

   Every contract violation is recorded instead of failing, and the sorted,
   versioned baseline is written at run end:

   ```text
   [Gesso] Baseline written: 42 violation(s) → /path/to/gesso-baseline.json
   ```

3. Commit `gesso-baseline.json`. From now on every normal run loads it and
   suppresses baselined failures; new violations fail as usual.

The file is deterministic — fully sorted, no timestamps — so regenerating an
unchanged contract produces a byte-identical file and diffs stay reviewable.
Its format is a versioned compatibility surface; see
[versioning.md](versioning.md#whats-covered-by-semver).

## What counts as "the same violation"

Each violation is identified by a fingerprint:
`(spec, method, path template, status, content type, category, parameter,
instance path, keyword)`. Two properties make it survive unrelated change:

- **Message wording is excluded.** Validator prose may improve between
  releases without invalidating the baseline.
- **Numeric JSON Pointer segments are canonicalized to `*`.** The same schema
  defect reported at `/data/0/id` and `/data/3/id` is one entry, regardless
  of test-data size or ordering. Property names are percent-encoded in the
  file (`/%C3%A9` for `é`), unlike `instance_path` in the validation JSON.

Fixed HTTP methods normalize to their canonical uppercase form (`get` and
`GET` are one entry). OpenAPI 3.2 custom `additionalOperations` methods are
case-sensitive, so `COPY` and `copy` are distinct entries — a baselined
`COPY` violation never absorbs a new `copy` violation.

Non-body violations carry the parameter / response-header / security-scheme
name plus the failing keyword, so a known `limit` violation does not absorb a
future `page` violation, and a known "`limit` missing" does not absorb a
future "`limit` has the wrong type". Violations with neither a name nor a
keyword (structural spec errors, error-boundary captures) collapse per
operation and category — a documented trade-off.

Body-decode failures (unparseable JSON, an unreadable or non-seekable PSR-7
stream) carry the synthetic `parse` keyword, so a baselined decode failure
never absorbs a genuinely empty body on the same operation — and vice
versa.

## Generating under parallel runners

Under paratest or Pest `--parallel`, each worker sees only its slice of the
suite, so no single worker may write the baseline file. Generation instead
follows the same two-step workflow as [parallel coverage](parallel.md): each
worker stages its collected fingerprints in its sidecar (the `baseline` key), and
the merge step unions them into the committed file:

```bash
# 1. Run the parallel suite in generation mode — failures are demoted,
#    fingerprints ride the worker sidecars.
GESSO_BASELINE_GENERATE=1 vendor/bin/paratest --processes=4

# 2. Union the worker halves and write the baseline.
vendor/bin/gesso coverage:merge \
    --spec-base-path=openapi/bundled \
    --baseline="violations=gesso-baseline.json"
```

The union is deterministic — the same contract debt produces a byte-identical
file regardless of how tests were distributed across workers.

The merge fails loudly (exit 1, sidecars preserved for a retry) instead of
writing a wrong or missing baseline when:

- sidecars carry baseline data but `--baseline="violations=…"` was not given —
  discarding it would silently hide the violations the workers demoted;
- `--baseline="violations=…"` was given but some sidecar carries no baseline data
  (a worker ran without generation mode, or on a pre-2.2 library version) —
  the union would be an incomplete baseline;
- a worker ran a process-isolated test whose child process did not report
  back (any child before PHPUnit 13.4, and a PHPT test's child on every
  version), so its violations never reach the worker's sidecar, or the
  worker's Gesso version is too old to say whether it did;
- `--baseline="violations=…"` was given but no sidecars exist at all.

Because generation demotes failures per worker, the merge step is what makes
the run trustworthy — wire both steps into the same CI job so a forgotten
merge cannot leave a green run with no baseline written. As with sequential
generation, run the full suite: per-worker slices are expected, but a
`--filter`ed parallel run cannot be detected and would bake an incomplete
baseline.

## Enforcement semantics

- A failing assertion is suppressed only when **every** one of its violations
  is baselined. One new violation fails the assertion with the full,
  unmodified error output (including the baselined violations — fix or
  regenerate deliberately, never silently).
- The PSR-7 exchange assertion evaluates each failing side independently and
  passes only when all failing sides are fully baselined.
- A missing or malformed `baseline['violations']` file is FATAL at bootstrap. A typo'd path
  must not silently disable suppression.
- A body that fails to decode as JSON is baselined as a body-category entry
  with the synthetic `parse` keyword. In the Laravel and Symfony adapters it
  carries no matched status/content-type context (the failure happens before
  path matching); the PSR-7 adapter folds the failure into the validation
  result as a `parse`-keyword issue with its matched context. Either way,
  validation still continues against a placeholder body so violations
  elsewhere in the request/response are not masked — and the placeholder's
  own body verdicts are treated as artifacts of the decode failure: they are
  neither recorded at generation time nor required to be baselined at
  enforcement time.
- The `response.content_type` note — emitted when an undeclared `+json`
  Content-Type fell through to the first JSON key, see
  [supported-features.md](supported-features.md#body-validation) — explains
  the body errors beside it rather than being a violation of its own. It is
  neither recorded nor required to be baselined, so a baseline written before
  the note existed keeps suppressing the same failure.
- While a baseline is active the `validation.max_errors` cap is lifted: a truncated
  error list could hide a new violation behind baselined ones. Failure output
  may therefore list more errors than the configured cap.

## The end-of-run summary

Every full enforcement run prints one line to stderr:

```text
[Gesso] baseline: 42 entries, 40 hit, 2 stale (removable).
```

`hit` counts baseline entries that occurred during the run; `stale` counts
entries that never occurred — debt that has been fixed and can be removed
from the file.

## Ratcheting down

Stale entries are the ratchet-down signal. `baseline_stale['violations']` in
`gesso.php` controls how they are reported:

| Value | Behavior |
|---|---|
| `note` (default) | Stale entries are listed on stderr and in the GitHub Actions step summary |
| `fail` | Same listing, and the run exits non-zero, so entries that are no longer needed must be removed. Entries a pull request adds are caught by [`baseline:diff`](#stopping-the-baseline-from-growing) |
| `off` | Stale entries are not evaluated |

To shrink the baseline, delete the listed entries from the file (or re-run
the generation command, which rewrites the file to exactly the current debt).
Hand-edited entries are re-normalized on load, so removing an entry is safe
without regenerating.

Stale evaluation needs a complete, clean run: an entry is only provably
gone when every assertion that could hit it actually ran. It is therefore
skipped — entries/hits are still reported, and the `fail` gate never trips —
in three cases:

- **Partial runs** (`--filter` / `--testsuite` / path arguments, and PHPUnit
  13's `--test-files-file` / `--run-test-id` / `--test-id-filter-file`): the
  subset cannot prove an entry no longer occurs.
- **Runs that did not complete cleanly**: any failed, errored, skipped, or
  incomplete test, a skipped test suite (class-level requirements), or a
  truncated run (any `--stop-on-*` flag, hook failures — detected by
  comparing the planned test count against the tests that actually
  finished): later assertions may never have executed, so an unhit entry
  proves nothing.
- **Runs with process-isolated tests whose child process did not report
  back** (`#[RunInSeparateProcess]`, `#[RunTestsInSeparateProcesses]`, or
  `processIsolation="true"`). On PHPUnit 13.4 and later Gesso's extension
  also runs in PHPUnit's child process: the baseline is applied there, its
  hits, generated entries and coverage return to the main process, and the
  run is evaluated as usual. The child also applies the rest of `gesso.php`
  (`validation.max_errors`, skipped response codes, the `strict.*.per_call`
  modes, discriminator enforcement), so an isolated test can newly fail a check it
  used to run without. Before PHPUnit 13.4, for a PHPT test's child process,
  and for a child that dies or cannot write its report, the extension's
  work does not come back: a baselined violation in such a test still fails
  it, and a hit is never counted, even when the test catches the failure and
  passes.

### Ratcheting down under parallel runners

Under paratest or a CI matrix, each worker sees only its share of the suite,
so no worker reports stale entries. Instead each enforcing worker stages the
entries it hit in its sidecar (the `baselineHits` key), and
`gesso coverage:merge` evaluates their union against `baseline.violations`
from `gesso.php`:

```bash
# Workers enforce baseline.violations and stage their hits.
vendor/bin/paratest --processes=4

# The merge prints the summary and applies baseline_stale['violations'].
vendor/bin/gesso coverage:merge --config=gesso.php
```

The merge prints the same summary and listing as a sequential run, and
`baseline_stale['violations']` in `gesso.php` (or
`--baseline-stale="violations=<mode>"` on the merge) picks the mode. Under
`fail` the merge exits `1` and keeps the sidecars, so after removing the
listed entries you can re-run the merge without re-running the suite: each
sidecar carries the baseline its worker enforced, and a file that only lost
entries since is still evaluated. The merge reads the file only from
`gesso.php`; `--baseline="violations=…"` still only writes a generated
baseline. A `baseline_stale['violations']` (or the flag) without
`baseline.violations` exits `2`, as it does in the PHPUnit extension.

The merge also reports entries that were removed from the file while a worker
still hit them, since the workers' next run would fail on them:

```text
[Gesso] FATAL: [GSO415] 1 baseline entry removed from gesso-baseline.json still occurred in this run and would no longer be suppressed:
  - <entry>
```

It follows the same mode: `FATAL` and exit `1` (sidecars kept) under `fail`,
`NOTE` under `note`, nothing under `off`. A hit is evidence even from a partial
run, so this is reported when stale evaluation is skipped too.

The merge skips stale evaluation with a NOTE, and the `fail` gate never
trips, when a worker cannot prove its share:

- a sidecar carries no hit data: that worker had no `baseline.violations`, or
  ran a Gesso version that does not stage hits. With `baseline.violations`
  configured the merge says so even when no sidecar has hit data, without
  opening the file;
- the file lists an entry some worker did not enforce (it was added after the
  workers ran), so no worker could have hit it. Re-run the workers against the
  current baseline;
- a worker ran a partial selection. A paratest worker counts every selection
  flag. A named shard (`GESSO_SIDECAR_TOKEN`) selects its share with
  `--testsuite`, so only `--testsuite` / `--exclude-testsuite` are ignored
  and every other flag (`--filter`, `--group`, paths, …) counts;
- a worker did not complete cleanly or ran a process-isolated test whose
  child process did not report back (the same rules as a sequential run),
  or ran no tests at all (for example a
  `--testsuite` name that matches nothing);
- the sidecars come from named shards and the merge was not given
  `--expect-sidecars=<N>`: without the shard count, a shard that never
  reported is invisible and its entries would look stale;
- one named shard wrote more than one sidecar (a retried job whose first
  attempt's sidecar was also downloaded): `--expect-sidecars` counts files, so
  the duplicate could hide a shard that never arrived. When paratest runs
  inside a named shard, each of its workers counts separately.

Without `baseline.violations` in the merge's `gesso.php` the hits are noted
and not evaluated.

Workers cannot see every way a run can be narrowed (see
[Limitations](#limitations)), so a stale entry reported by the merge is less
certain than one from a sequential run. Use `note` unless your CI is the
documented [testsuite matrix](parallel.md#sharded-ci-jobs) merged with
`--expect-sidecars`.

## Stopping the baseline from growing

Stale evaluation only works in one direction: it finds entries that are no
longer needed, from a test run. It cannot see a pull request that adds entries
to `gesso-baseline.json`, by hand or by regenerating it, because the new
violation is then "known" and the run stays green.

`gesso baseline:diff` covers the other direction. It compares the file on the
pull request with the file on the base branch as sets, and exits `1` with
[`GSO407`](failure-codes.md#gso407) when the pull request's file lists an entry
the base does not. Entries are compared after the same normalisation a test
run applies, so reordering, duplicates and numeric array indexes (`/data/0/id`
against `/data/*/id`) do not count as growth. `get` and `GET` compare equal
only for the fixed HTTP methods; OpenAPI 3.2 `additionalOperations` methods
are case-sensitive, so `copy` and `COPY` are different entries.
Removed entries are counted, never a failure.

```yaml
on:
  pull_request:
    # labeled / unlabeled re-run the job when the label changes.
    types: [opened, synchronize, reopened, labeled, unlabeled]

# ...

- name: Baseline must not grow
  env:
    ALLOW: ${{ contains(github.event.pull_request.labels.*.name, 'baseline-growth') && '--allow-growth' || '' }}
    BASE_SHA: ${{ github.event.pull_request.base.sha }}
  run: |
    git fetch --no-tags origin "${BASE_SHA}"
    if git cat-file -e "FETCH_HEAD:gesso-baseline.json" 2>/dev/null; then
      git show "FETCH_HEAD:gesso-baseline.json" > "${RUNNER_TEMP}/base.json"
    else
      printf '%s\n' '{"baseline_version":1,"violations":[]}' > "${RUNNER_TEMP}/base.json"
    fi
    vendor/bin/gesso baseline:diff \
      --base="${RUNNER_TEMP}/base.json" --head=gesso-baseline.json ${ALLOW}
```

- The labels are read from the event that started the run. Without the
  `labeled` and `unlabeled` types, adding or removing the label does not re-run
  the job.
- `BASE_SHA` is the base commit recorded in the event, not the moving tip of
  the base branch, so re-running the job compares against the same commit.
- A failed `git fetch` fails the step; it is not treated as a first adoption.
- The `else` branch is for the pull request that introduces the baseline. An
  empty base makes every entry "added", so that pull request also exits `1`
  until a maintainer adds the label.
- `${ALLOW}` is unquoted on purpose, so an empty value passes no argument.
- `--allow-growth` is the only way to accept growth. It takes no value
  (`--allow-growth=0` is a usage error), and the command still lists every
  added entry in the job log. Keep it behind a pull-request label that only
  maintainers apply, so the decision stays outside the files a change can edit.
- A missing, empty or malformed `--base` or `--head` exits `2`, as do two
  files of different kinds. `--format=json` prints the result for tooling
  ([CLI reference](cli.md#baselinediff-json)).

## Regenerating under a coding agent

A coding agent asked to make a failing suite pass can run
`GESSO_BASELINE_GENERATE=1` and turn every failure into a known violation.
When a [coding agent is detected](setup.md#agent-failure-output), each
successful regeneration of the violation, [coverage](coverage-baseline.md),
or [enum binding](enum-drift.md#binding-baseline) baseline prints a warning to
stderr after the "written" line. It compares the new file with the one it
replaced and names what the new file accepts that the old one did not:

```text
[Gesso] Baseline written: 43 violation(s) → gesso-baseline.json
[Gesso] WARNING: a coding agent regenerated the violation baseline gesso-baseline.json: 3 entries added (40 -> 43 entries, 0 removed).
  Each added entry turns a failing contract check into a known violation:
  + [front] GET /v1/pets status=200 content-type=application/json response.body instance_path=/data/*/id keyword=type
  ...
  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.
```

- The warning prints on every agent regeneration, including one that adds
  nothing. It lists at most 20 entries, then points at the written file for
  the rest.
- A missing previous file counts every entry as added. A previous path that
  is not a regular file, or cannot be read or parsed, is reported as such,
  without a comparison.
- For the enum binding baseline it lists removed and re-pointed bindings
  (which [GSO408](failure-codes.md#gso408) would have failed on) and added ones
  ([GSO409](failure-codes.md#gso409)).
- `php artisan gesso:rules` prints the same warning for the
  [Laravel rule baseline](laravel-rule-parity.md#baseline).
- A refused or failed write prints no warning. Under parallel runners, the
  `gesso coverage:merge` step that writes the violation or coverage baseline
  prints its warning. The enum binding baseline is written, and warned about,
  by the process that starts the run (the paratest or Pest `--parallel`
  parent); workers never warn.
- Under an agent, the one-line [`summary`](coverage.md#summary-mode) report
  also counts `, N violation baseline entries hit`: the distinct entries this
  run matched, or the entries a generation run demoted.

The warning is advisory and the exit code does not change. For the violation
and coverage baselines, the gate is
[`gesso baseline:diff`](#stopping-the-baseline-from-growing) in CI; it does
not accept an enum binding baseline (exit `2`), so review changes to that
file in the pull request diff. Without a detected agent, generation output is
unchanged.

## Limitations

- **Parallel runners:** enforcement works per worker, generation through the
  sidecar merge (see
  [Generating under parallel runners](#generating-under-parallel-runners)),
  and stale entries are evaluated by the merge (see
  [Ratcheting down under parallel runners](#ratcheting-down-under-parallel-runners)).
  The merge can still report an entry as stale that a full run would hit:
  - Selection made only in paratest's parent process is invisible to the
    workers: paratest's own `--testsuite`, path arguments and `--shard`, and
    any PHPUnit selection option paratest does not forward to them (such as
    PHPUnit 13's `--run-test-id` / `--test-id-filter-file` given to
    paratest). The same options given to a named shard's PHPUnit are
    detected.
  - `--retry` is not handled: PHPUnit 13 can re-run a failed test until it
    passes, so a retried run can look clean.
  - A paratest worker that dies without writing a sidecar or a failure
    marker leaves no trace. A CI matrix should pass `--expect-sidecars`.
- Tests that back up static properties (`#[BackupStaticProperties]`,
  `backupStaticProperties="true"`) keep their hits and generated entries.
- Before PHPUnit 13.4, process-isolated tests are outside the baseline: a
  baselined violation fails them and stale evaluation is skipped (see
  above). The same holds on every version for a PHPT test and for a child
  process that dies before reporting back. A sequential generation run that
  starts such a child is refused with a WARNING, writes no file, and exits
  non-zero, so the committed baseline does not lose their entries. Under
  parallel runners `gesso coverage:merge` refuses the same way with a FATAL
  when any worker started one, or when a worker's Gesso version is too old
  to say whether it did.
- The completion check counts failed, errored, skipped and incomplete tests
  and the finished-test count; a broken data provider or a risky-test
  timeout is not counted, so such a run can still look clean.
- Suppression is per assertion, not per test: an assertion mixing baselined
  and new violations fails as a whole (by design — see enforcement
  semantics).
