# Coverage baseline

The [coverage threshold gate](coverage.md#coverage-threshold-gate) answers
"is coverage above N%". That is a poor fit for "coverage must not get worse",
because a percentage has to be maintained by hand:

- setting the threshold below the current rate leaves headroom, so several
  responses can go uncovered without failing;
- setting it exactly at the current rate couples the gate to the
  **denominator** — documenting one new response in the spec fails an
  otherwise unrelated PR, and the message only reports a percentage, not
  which row caused it;
- improving coverage without also raising the threshold silently restores
  the headroom, and CI stays green while the ratchet loosens.

The coverage baseline gates the **set** of uncovered responses instead. It is
the [violation baseline](baseline.md) idea applied to coverage: commit
today's gaps, fail on new ones by name, and let the ratchet show up as a diff.

## Quick start

1. Point the PHPUnit extension at a coverage baseline file in the root
   `gesso.php` (registered with
   `<bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>`):

   ```php
   return [
       'spec' => ['base_path' => 'openapi/bundled'],
       'baseline' => ['coverage' => 'gesso-coverage-baseline.json'],
   ];
   ```

2. Generate it from a full run (no `--filter`):

   ```bash
   GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit
   ```

   ```text
   [Gesso] Coverage baseline written: 105 uncovered response(s) → /path/to/gesso-coverage-baseline.json
   ```

3. Commit the file. Every later run compares its uncovered set against it.

`GESSO_BASELINE_GENERATE` drives every configured baseline: if
`baseline['violations']` or the
[enum binding baseline](enum-drift.md#binding-baseline) `baseline['enum_bindings']`
is configured too, one command regenerates each of them. The enum binding
baseline is written at bootstrap, the other two at the end of the run (or by
`gesso coverage:merge`). Configuring only `baseline['coverage']` is fine — the
others stay uninvolved. When you meant to regenerate only the coverage
baseline, restore the other files from version control before committing.

The file is deterministic — fully sorted, no timestamps — so regenerating an
unchanged suite produces a byte-identical file. Its format is a versioned
compatibility surface; see
[versioning.md](versioning.md#whats-covered-by-semver).

## What an entry is

One entry per response the run did not validate successfully, at the same
granularity coverage is measured at:

```json
{
    "spec": "front",
    "method": "GET",
    "path": "/v1/pets",
    "status": "500",
    "content_type": "application/json"
}
```

`status` is the spec's response key (`200`, `5XX`, `default`), not an observed
HTTP status. `content_type` is `*` for responses declared without a `content`
block (204-style). Fixed HTTP methods normalize to uppercase; OpenAPI 3.2
custom `additionalOperations` methods stay case-sensitive. A webhook or
callback response has its address as `path` (`#/webhooks/newPet`); see
[Webhooks and callbacks](webhooks-and-callbacks.md#coverage).

**Violated responses are baselined too.** A response that was checked and
never passed validation is not covered, also when the
[violation baseline](baseline.md) accepts its failures.

**Skipped responses are baselined too.** A response matched by
`validation.skip_response_codes`, or one whose content type has no schema
engine, counts as not covered — exactly as it does in the numerator of
`coverage.min_coverage.response`.
Including it means switching from the percentage gate to the baseline never
weakens the gate.

## Enforcement semantics

Every full run prints one summary line to stderr:

```text
[Gesso] coverage baseline: 105 entries, 105 uncovered response(s) in this run, 0 covered now.
```

An uncovered response that is **not** in the file fails the run and is named:

```text
[Gesso] FATAL: [GSO403] 2 response(s) are not covered and are not listed in the coverage baseline:
  - [front] DELETE /v1/pets/{id} status=204 content-type=*
  - [front] GET /v1/pets status=500 content-type=application/json
  Action: cover them with a test, or accept them by regenerating the baseline with `GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit`.
```

Because the gate compares sets, documenting a new response in the spec does
not fail an unrelated PR — as long as that response is covered. If it is not,
the failure names it and says so, which is the intended behavior arriving for
the intended reason.

The gate is skipped, with a one-line NOTE, when it cannot be evaluated
honestly:

- **Partial runs** (`--filter` / `--testsuite` / path arguments): a subset
  leaves responses uncovered that the full suite covers.
- **Runs that did not complete cleanly** (any failed, errored, skipped, or
  incomplete test, or a truncated `--stop-on-*` run): a test that never
  reached its contract assertion leaves its responses uncovered, and
  reporting those as regressions would bury the real failure.

A run that recorded no contract coverage at all is FATAL rather than a
vacuous pass — an empty uncovered set there means "no data", not "no gaps".

## Ratcheting down

Baseline entries that are covered now — the ratchet-down signal — are
reported per `baseline_stale['coverage']`:

| Value | Behavior |
|---|---|
| `note` (default) | Entries are listed on stderr as removable |
| `fail` | Same listing, and the run exits non-zero, so entries that are covered now must be removed. Entries a pull request adds are caught by [`baseline:diff`](#stopping-the-baseline-from-growing) |
| `off` | Entries that are covered now are not reported |

```text
[Gesso] NOTE: [GSO404] 1 coverage baseline entry(ies) are covered now and can be removed from the baseline file:
  - [front] GET /v1/pets status=500 content-type=application/json
```

Delete the listed entries, or re-run the generation command — it rewrites the
file to exactly the current gaps. Either way the improvement appears in the
diff, so it cannot be forgotten the way a threshold bump can. Entries for
responses the spec no longer declares are reported the same way, since they
can never be covered again. Entries of an operation that reaches a
[broken `$ref`](supported-features.md) are not reported: its responses cannot
be read until the reference is fixed.

## Stopping the baseline from growing

Stale evaluation only works in one direction: it finds entries that are no
longer needed, from a test run. It cannot see a pull request that adds entries
to `gesso-coverage-baseline.json`, by hand or by regenerating it, because the new
uncovered response is then "known" and the run stays green.

`gesso baseline:diff` covers the other direction. It compares the file on the
pull request with the file on the base branch as sets, and exits `1` with
[`GSO407`](failure-codes.md#gso407) when the pull request's file lists an entry
the base does not. Entries are compared after the same normalisation a test
run applies, so reordering and duplicates do not count as growth. `get` and `GET` compare
equal only for the fixed HTTP methods; OpenAPI 3.2 `additionalOperations`
methods are case-sensitive, so `copy` and `COPY` are different entries.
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
    if git cat-file -e "FETCH_HEAD:gesso-coverage-baseline.json" 2>/dev/null; then
      git show "FETCH_HEAD:gesso-coverage-baseline.json" > "${RUNNER_TEMP}/base.json"
    else
      printf '%s\n' '{"coverage_baseline_version":1,"uncovered_responses":[]}' > "${RUNNER_TEMP}/base.json"
    fi
    vendor/bin/gesso baseline:diff \
      --base="${RUNNER_TEMP}/base.json" --head=gesso-coverage-baseline.json ${ALLOW}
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

A regeneration under a detected coding agent also prints a warning naming the
added responses; see [Regenerating under a coding agent](baseline.md#regenerating-under-a-coding-agent).

## Parallel runners

A paratest worker sees only its slice of the suite, so no worker can decide
whether a response is covered. Workers therefore neither generate nor enforce;
the merge step owns both halves, reading the same merged coverage state it
already renders reports from:

```bash
# Generate
GESSO_BASELINE_GENERATE=1 vendor/bin/paratest --processes=4
GESSO_BASELINE_GENERATE=1 vendor/bin/gesso coverage:merge \
    --spec-base-path=openapi/bundled \
    --baseline="coverage=gesso-coverage-baseline.json"

# Enforce
vendor/bin/paratest --processes=4
vendor/bin/gesso coverage:merge \
    --spec-base-path=openapi/bundled \
    --baseline="coverage=gesso-coverage-baseline.json" \
    --baseline-stale="coverage=fail"
```

The merge exits 1 when a response is newly uncovered, when no sidecars were
found, or when no coverage was recorded. It exits 2 when the baseline file
cannot be read or written, and for usage errors (an unknown
`--baseline-stale="coverage=…"` value, or that flag without
`--baseline="coverage=…"`).

On any of those failures the sidecars are **kept** instead of cleaned up, as
the violation baseline does. Every recovery re-runs the merge, not the suite:
fix a typo'd path, free disk space for the write, or accept the reported
regressions by re-running with `GESSO_BASELINE_GENERATE=1`.

A generation worker that cannot write its sidecar — and cannot drop a failure
marker either — fails the parallel run rather than letting the merge build a
baseline from the surviving workers, which would record the lost worker's
covered responses as uncovered and loosen the ratchet for good.

Unlike the sequential path, the merge has no view of whether the suite passed,
so a red parallel run can report responses of failed tests as newly uncovered.
Check the test run's own exit code first — the same caveat the threshold gate
has here.

## Using it alongside the threshold gate

They are independent and can both be configured, but the baseline is the
stronger of the two for regression protection. The `endpoint` and
`sdk_exercise` members of `coverage.min_coverage` still measure things the
coverage baseline does not, so keeping those while dropping `response` is a
reasonable setup.
