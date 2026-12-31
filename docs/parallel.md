# Parallel test runners (paratest / Pest `--parallel`)

Coverage state is per-process. Under parallel runners — `brianium/paratest` or
`pest --parallel` (which delegates to paratest) — each worker boots its own
PHPUnit, runs a slice of the suite, and would otherwise emit its own slice
report. Without coordination each report file ends up containing whichever
worker finished last, and the `GITHUB_STEP_SUMMARY` ends up with N partial
reports stacked on top of each other.

The coverage extension solves this with a two-step workflow that mirrors
`phpunit/php-code-coverage`:

1. **Workers** drop a JSON sidecar per process. The extension auto-detects
   paratest by looking at `TEST_TOKEN` (set in every paratest child) and
   short-circuits rendering — no console output, no report files,
   no `GITHUB_STEP_SUMMARY` append from the worker. `GESSO_SIDECAR_TOKEN`
   requests the same thing explicitly, for runners nothing detects; see
   [Sharded CI jobs](#sharded-ci-jobs).
2. **A single merge step** reads the sidecars, union-merges them via the
   same rules `OpenApiCoverageTracker::recordResponseOn()` applies, and emits
   the combined report.

## Workflow

```bash
# 1. Run tests in parallel — workers write sidecars only.
vendor/bin/pest --parallel --processes=4
# (or `vendor/bin/paratest --processes=4`)

# 2. Merge sidecars into a single coverage report.
vendor/bin/gesso coverage:merge \
    --spec-base-path=openapi/bundled \
    --spec-name=front,admin \
    --output-file=coverage-report.md
```

`vendor/bin/gesso coverage:merge` flags:

| Flag | Default | Description |
|---|---|---|
| `--spec-base-path=<path>` | — (required) | Path to bundled spec directory |
| `--spec-name=<name>` | `spec.names`, else `spec.default` | Spec name; repeatable or comma-separated |
| `--strip-prefix=<prefix>` | — | Request-path prefix to strip; repeatable or comma-separated |
| `--sidecar-dir=<path>` | `sys_get_temp_dir()/openapi-coverage-sidecars` | Where workers wrote sidecars |
| `--format=<name>` | `text`; `markdown` with `--output-file` | `text` / `markdown` / `json` / `junit` / `html`. Rendering of the primary report. See [CLI reference](cli.md#merge-output) |
| `--output-file=<path>` | — | Primary report output path: the `--format` rendering, Markdown by default |
| `--report=<format>:<path>` | — | Also write a `json`, `junit` or `html` report to `<path>`; repeatable. JSON schema: [`coverage-json-schema.md`](coverage-json-schema.md); JUnit: [Coverage output formats](ci.md#coverage-output-formats); HTML: [`coverage-html-output.md`](coverage-html-output.md) |
| `--github-step-summary=<path>` | `$GITHUB_STEP_SUMMARY` | Append Markdown report to this file |
| `--console-report=<mode>` | `default` (`summary` under a [detected coding agent](setup.md#agent-failure-output)) | `default` / `all` / `uncovered_only` / `active_only` / `summary`. See [Console modes](coverage.md#console-modes) |
| `--min-coverage="endpoint=<pct>,response=<pct>,sdk_exercise=<pct>,constrained_response=<pct>,strict=<bool>"` | — (no gate) | Threshold gates (see [Coverage threshold gate](coverage.md#coverage-threshold-gate)): fully-covered endpoints, `(method, path, status, content-type)` responses, eligible response schemas attempted by SDK decoder callbacks, and validated responses that are not [unconstrained](coverage.md#unconstrained-responses). A miss exits non-zero; `strict=false` only warns. Name only the members you need |
| `--strict-required="run=<mode>"` | `off` | `off` / `warn` / `fail`. Assert no schema under-description drift across worker observations. A `per_call=off\|warn` member is accepted and left to the workers. See [`strict-required.md`](strict-required.md#paratest) |
| `--strict-additional-properties="run=<mode>"` | `off` | `off` / `warn` / `fail`. Report returned response properties absent from schema declarations. See [`strict-additional-properties.md`](strict-additional-properties.md#parallel-test-runners) |
| `--baseline="violations=<path>,coverage=<path>"` | — | `violations`: union the violation-baseline halves staged by a `GESSO_BASELINE_GENERATE=1` parallel run and write the merged baseline ([`baseline.md`](baseline.md#generating-under-parallel-runners)). `coverage`: gate the merged coverage against a committed set of known-uncovered responses, or write the file when `GESSO_BASELINE_GENERATE=1` is set ([`coverage-baseline.md`](coverage-baseline.md#parallel-runners)) |
| `--baseline-stale="coverage=<mode>,violations=<mode>"` | `note` | `off` / `note` / `fail`. `coverage`: how coverage-baseline entries that are covered now are reported. `violations`: how violation-baseline entries no worker hit are reported, against `baseline.violations` in `gesso.php` ([`baseline.md`](baseline.md#ratcheting-down-under-parallel-runners)) |
| `--expect-sidecars=<n>` | — | Fail unless exactly `n` sidecars are present. See [Sharded CI jobs](#sharded-ci-jobs) |
| `--run-id=<id>` | `$GESSO_RUN_ID`, else the run that wrote the newest sidecar | Merge only this run's sidecars; other runs' files are listed in a NOTE and left in place. See [Stale sidecars](#stale-sidecars-from-earlier-runs) |
| `--no-cleanup` | (cleanup is on by default) | Keep sidecar files after merge |
| `--config=<path>` | `./gesso.php` when present | [`gesso.php`](configuration.md) to default the options above from |

Without flags, the merge reads `./gesso.php` (or `--config`) and takes the
same keys the PHPUnit extension does: `spec.*`, `coverage.*`, `strict.*.run`,
`baseline.coverage`, `baseline_stale.coverage` and `baseline_stale.violations`.
`baseline.violations` is the file the merge evaluates the workers' hits
against; on a `GESSO_BASELINE_GENERATE=1` run it is also where the merge writes
the generated baseline (the only time it writes it). Paths
in the file resolve against its directory. `coverage.report_output.markdown`
defaults `--output-file` only when `--format` is not given, so `--format=json`
still prints to stdout. An explicit flag wins over the file; `GESSO_CONSOLE_OUTPUT`
still wins over both.

Sidecar dir defaults are deliberately stable — workers and the merge CLI
use the same `sys_get_temp_dir()/openapi-coverage-sidecars` path, so a
trivial CI step has no extra config to keep in sync. If `sys_get_temp_dir()`
is unavailable in your runner, set `coverage.sidecar_dir` in `gesso.php`: the
workers and the merge CLI both read it.

On POSIX systems, Gesso creates a missing sidecar directory with mode `0700`
and publishes sidecars and worker-failure markers with mode `0600`. For
local-user safety, both workers and the merge command reject a sidecar directory
that is itself a symbolic link, is writable by group or other users, or is
owned by a different user than the one running them. The merge command also
rejects symbolic-link sidecar files instead of following them, and requires
each sidecar to be non-group/world-writable and owned by the current user. The
permission-bit and ownership checks are not applied on Windows, whose ACL model
is not represented by POSIX mode bits; the ownership check also needs the
`posix` extension. Use a dedicated directory rather than `/tmp` itself; the
default already does this.

## What the parallel run itself reports

A parallel run exits `0` when its tests pass, whatever the coverage is: no
process of it sees the whole suite. When `gesso.php` configures a gate, the
process that starts the workers says so below the test result:

```text
[Gesso] NOTE: this parallel run did not evaluate coverage.min_coverage. Run `vendor/bin/gesso coverage:merge` to get the coverage report and the result.
```

It names `coverage.min_coverage`, `strict.required.run`,
`strict.additional_properties.run`, `baseline.coverage`, and
`baseline_stale.violations` when that is `fail`. When the run read a
`gesso.php` other than the one in the working directory, the command carries
its path as `--config`. The NOTE goes to stderr.

A [partial run](ci.md#partial-test-runs-filter-testsuite-path-args) evaluates
only `strict.additional_properties.run`. A partial parallel run names that one,
and suggests the same selection without the parallel option: a merge would hold
the selection to the threshold of the whole suite. A shard named with
`GESSO_SIDECAR_TOKEN` prints no NOTE.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | Merge completed; warnings may have been written to stderr. |
| `1` | A gate failed (threshold, strict, baseline, expected shard count). |
| `2` | Command-line usage is invalid (including an unknown or removed flag), a sidecar or baseline file cannot be read, or a report or baseline file cannot be written. |

Gesso 2.x exited `1` for the I/O failures; a CI step that only checks for a
non-zero exit needs no change.

Shared conventions: [CLI reference](cli.md#exit-codes).

## Sharded CI jobs

Splitting a suite across CI *jobs* — one runner per testsuite, to keep each
job inside a time budget — puts every runner in the same position as a
paratest worker: it holds one slice of the state and nothing else can see it.
Nothing in the environment says so, though, so each job has to name itself:

```yaml
strategy:
  matrix:
    suite: [Unit, Feature, E2E]
steps:
  - run: vendor/bin/phpunit --testsuite=${{ matrix.suite }}
    env:
      GESSO_SIDECAR_TOKEN: ${{ matrix.suite }}
  - uses: actions/upload-artifact@v4
    with:
      name: gesso-sidecars-${{ matrix.suite }}
      path: /tmp/openapi-coverage-sidecars
```

`GESSO_SIDECAR_TOKEN` does exactly what `TEST_TOKEN` does for paratest — the
process writes its sidecar and renders nothing — and its value names the
sidecar (`part-<token>-<pid>[.<run-id>].json`), so artifacts downloaded from
several runners into one directory cannot collide. It takes priority over
`TEST_TOKEN`, so a sharded job may still run paratest inside it: the shard
name namespaces the files and the pid keeps that job's workers apart. A blank
or unset value leaves the run rendering in process, unchanged.

Optionally set <code v-pre>GESSO_RUN_ID: ${{ github.run_id }}-${{ github.run_attempt }}</code>
on the shard jobs *and* the merge job. It scopes every sidecar to this workflow
run, so a re-run that downloads into a directory with older artifacts merges
only its own. Without it all shards form one unscoped group, as before; setting
it on only some shards splits the fleet, so set it everywhere or nowhere.

The merge job then downloads every artifact into one directory and produces
the single report and the single gate evaluation for the whole suite:

```bash
vendor/bin/gesso coverage:merge \
    --spec-base-path=openapi/bundled \
    --sidecar-dir=sidecars \
    --expect-sidecars=3 \
    --strict-required="run=fail" \
    --min-coverage="response=80"
```

`--expect-sidecars=<n>` is worth setting whenever the shard count is known up
front. A shard that was cancelled — or that died before PHPUnit finished —
writes neither a sidecar nor a `failed-*.json` marker, because the marker only
covers "ran but could not write". The declared count is the only evidence that
absence leaves, and without it the merge reports the surviving shards' coverage
as if it were the whole suite. A mismatch in either direction is FATAL (exit 1)
and leaves the sidecars in place. Only the selected run's sidecars are counted
(see [Stale sidecars](#stale-sidecars-from-earlier-runs)), so a surplus means
the run itself produced more files than declared.

### Stale sidecars from earlier runs

Every sidecar and failure marker carries the id of the run that wrote it:
`GESSO_RUN_ID` when set, otherwise the paratest master's pid (every paratest or
Pest `--parallel` worker is a direct child of it). `coverage:merge` selects one
run — `--run-id`, then `GESSO_RUN_ID`, then the run that wrote the newest file —
and applies the failure-marker check and `--expect-sidecars` to that run only.
Files from other runs are named in one `[Gesso] NOTE` and are neither merged
nor deleted; cleanup removes only what was merged, and a failed gate keeps the
selected run's files so re-running the merge gates the same run rather than
falling back to an older one. A failure marker without a
run id (written by a worker on an older release) cannot be attributed to a run,
so it still fails every merge. A crashed or merge-less
earlier run therefore no longer poisons the next merge, and the sidecar
directory does not need to be emptied at the start of CI.

Two limits: concurrent runs sharing one directory must each set
`GESSO_RUN_ID`, since "newest" is a heuristic for runs that follow each other
(two runs whose newest files carry the same second fail the merge with a
request for `--run-id` rather than a guess); and without `ext-posix` (Windows) and without `GESSO_RUN_ID`, sidecars are
unscoped and every file in the directory counts, as in earlier releases.

Each shard is a partial run on its own, which is why none of them writes
a report file or `GITHUB_STEP_SUMMARY`, or evaluates a gate (a
violation baseline's stale entries included) — see
[Partial test runs](ci.md#partial-test-runs-filter-testsuite-path-args). The
merge step is the full-suite view, and
it owns those decisions for the whole matrix.

## Sidecar compatibility

Sidecars are a versioned worker-to-merge protocol, separate from the coverage
report in `coverage.report_output.json`. The current writer emits
`envelopeVersion: 10`: `coverage` is required, and `strictRequired`,
`strictAdditionalProperties`, `sdkExercise`, `deprecations`, `baseline`,
`baselineHits`, `schemaBranches`, `specDigests` and `testIndex` are optional
keys whose absence means the worker had no such tracker, or, for the two strict
halves, `schemaBranches`, `specDigests` and `testIndex`, that the worker did not
record (its own `strict.*` settings were all `off`, or
`coverage.schema_branches`, `coverage.spec_digest` or `coverage.test_index` was
off). The merge copies each worker's spec digests into the report and counts a
worker that recorded coverage on a spec without a digest for it as
`workers_missing`; it never computes a digest from the spec files itself. Only a
baseline-generation run (`GESSO_BASELINE_GENERATE=1`) writes `baseline`; only a
worker enforcing `baseline.violations` writes `baselineHits` (the entries it
hit, the baseline it enforced, whether its run was partial or incomplete,
and its shard name).

The merge reader accepts `envelopeVersion: 10` only. A sidecar with any other
envelope version, or a bare coverage state with no `envelopeVersion` (both
written by Gesso 2.x and earlier), fails the merge with an error naming
the writing release and envelope 10. Sidecars are per-run artifacts. Run every
worker and the merge step on the same Gesso version; reading another version's
sidecars is not promised. Re-run the suite after an upgrade instead of merging
sidecars left by the old one. A missing half is reported, not treated as
empty: a strict SDK exercise threshold requires every worker to carry SDK
exercise state (warn-only mode reports the missing workers and evaluates the
available observations), `--baseline="violations=…"` requires every worker to carry
the baseline half and to report that every child process it started
(process-isolated tests) reported back, which only PHPUnit 13.4+ children do,
and violation-baseline stale evaluation is skipped with a
NOTE unless every worker carries `baselineHits`.

Deprecation counts travel the same way. A worker never reaches the end-of-run
report, so it stages its per-id counts in the envelope and `coverage:merge`
writes the one summed `[Gesso deprecation]` line — silence there means no
worker used a deprecated surface. When some sidecar predates the deprecation
channel the merge says so instead, because a missing half and "this worker used
none" are the same absence.

`#[SkipOpenApi]` skips ride in the coverage state as an optional
`attributeSkips` key that current workers always write. When a worker's state
has none (it ran a Gesso from before the key existed), the merge prints
`[Gesso] NOTE: N of M worker sidecar(s) carry no #[SkipOpenApi] record …` and
the skipped-request counts in the report are a lower bound. See
[`#[SkipOpenApi]` in the report](coverage.md#skipopenapi-in-the-report).

[Schema-branch](coverage.md#schema-branches) observations are unioned across
the workers that recorded them: an outcome is seen when any worker saw it, and
proven possible when any worker proved it, so a location one worker could not
judge can be judged by another. When some worker sidecars carry none, the
merge prints `[Gesso] NOTE: N worker sidecar(s) carry no schema-branch
observations; the schema-branch report covers the other workers only.` and the
JSON report's `workers_missing` holds the same count. A sidecar from an older
Gesso that does not record a kind (for example `enum`, `oneOf` and `anyOf`, before 3.0.0-beta.6)
turns every row of that kind into an incomplete one, and the merge prints
`[Gesso] NOTE: N worker sidecar(s) do not record the schema-branch kind(s)
anyOf, enum, oneOf; those locations are reported as incomplete.`

Unknown envelope or tracker versions fail the merge rather than being guessed.
Strict-required state `version: 1` is also rejected because merging it with the
current nested-pointer shape would silently lose information. See the complete
[versioning policy](versioning.md#versioned-sidecar-compatibility) before
changing a sidecar shape or filename pattern.

## Memory per worker

> **Experimental.** The effect, range, and default of `validation.schema_cache_kb` may change in a 3.x minor release;
> see [Experimental surfaces](versioning.md#experimental-surfaces).

Request and response validation keep the schemas they have parsed, so a test
that validates against a schema an earlier test used does not parse it again.
`validation.schema_cache_kb` in [`gesso.php`](configuration.md) bounds them,
512 KiB by default:

```php
'validation' => [
    'schema_cache_kb' => 128,
],
```

- The budget is per process. Under a parallel runner every worker keeps its
  own cache, so N workers can hold N times the budget's worth.
- It is charged in the serialized length of the converted schemas plus 128
  bytes for each, not in PHP memory. A parsed schema retains up to about 28
  times what it is charged, so the default holds up to about 14 MB in each
  worker, on top of what the run already uses and within `memory_limit`.
- Schemas over the budget are dropped, least recently used first, and parsed
  again when they come back. A lower value trades that parsing time for
  memory; it never changes a verdict, an error, or coverage. `0` keeps only
  the schema used last, and a single schema larger than the budget is still
  kept while it is the latest one.
- Changing the value empties the cache. Setting the value already in force
  keeps it.
- In a Laravel test the application's value is the one in force: the service
  provider applies `config('gesso.validation.schema_cache_kb')` on every
  boot, after the PHPUnit extension. A value that is not a non-negative
  integer keeps the default there; in `gesso.php` it fails the run.

A lower budget lowers what a worker retains, but not always its peak: when
loading the spec takes more memory than validation ever holds, the peak is
set before the first test and stays where it was. To see what a value does
for one worker, run that worker's share of the suite on its own with
`vendor/bin/phpunit`, once with each value, and compare the `Memory:` line
PHPUnit prints at the end: the peak memory PHP took from the system. The
[benchmark notes](benchmarks/shared-schema-cache.md#lowering-the-budget) have
measurements for both cases.

## Notes

- **Sequential runs are unchanged.** Without `TEST_TOKEN` or
  `GESSO_SIDECAR_TOKEN` the extension renders inline as before. There is no
  need to wire the merge CLI into non-parallel CI jobs.
- **Pest plugin works under `--parallel`.** The expectations registered
  by the [Pest plugin](pest-plugin.md) record coverage through the
  same current `OpenApiCoverageTracker`, so each Pest worker drops a
  sidecar exactly like a paratest worker would. No additional wiring
  needed beyond the merge step shown above. Pest seals PHPUnit's event
  system before loading extensions in its parallel orchestrator, so the
  extension prints one `[Gesso] NOTE` there and registers nothing in that
  process; it runs no tests, and the workers report as usual.
- **`strict.required` and `strict.additional_properties` aggregate across
  workers.** A worker records observations, and exports them in the sidecar
  envelope, when its own `strict.<check>['run']` or `['per_call']` in
  `gesso.php` is not `off`; otherwise it skips the per-response work and
  leaves that half out. The merge step asserts the gate: it defaults to
  `strict.<check>['run']` in the same `gesso.php`, and an explicit
  `--strict-required` / `--strict-additional-properties` wins. A gate
  requested only through the merge flag finds no observations, so `fail`
  exits `1` and `warn` prints a WARNING, each naming how many workers did not
  record. See [`strict-required.md`](strict-required.md#paratest).
- **Enum drift is evaluated once, by the process that starts the run.**
  paratest bootstraps the extension in its master before spawning workers
  (Pest `--parallel` does the same in its orchestrator). That process runs
  the `enum_drift_*` scan and writes the single stderr /
  `GITHUB_STEP_SUMMARY` block; a strict drift there aborts the run before any
  worker starts. Workers (`TEST_TOKEN` set) skip the scan, and
  `gesso coverage:merge` plays no part. `GESSO_SIDECAR_TOKEN` shards are
  separate jobs and each evaluates once, as a sequential run does. The
  [enum binding baseline](enum-drift.md#binding-baseline) follows the scan:
  the starting process checks or writes it, so generate it from one job. A
  sequential run whose environment pre-sets `TEST_TOKEN` is treated as a
  worker and skips the scan too — unset `TEST_TOKEN`, or name shards with
  `GESSO_SIDECAR_TOKEN` instead.
- **Baseline generation aggregates across workers too.** An
  `GESSO_BASELINE_GENERATE=1` parallel run stages fingerprints in the
  sidecars; pass `--baseline="violations=<path>"` to the merge to write the union.
  See [`baseline.md`](baseline.md#generating-under-parallel-runners).
  Enforcing workers stage the entries they hit, and the merge reports the
  entries no worker hit as stale; see
  [`baseline.md`](baseline.md#ratcheting-down-under-parallel-runners).
- **Worker counts are not exposed by paratest.** A child cannot reliably
  tell how many siblings it has, so the merge has to run as a separate
  step rather than auto-firing from "the last worker." This matches how
  PHPUnit's own coverage merging works (`phpcov merge`).
- **Sidecars are cleaned up by default.** Run with `--no-cleanup` if you
  want to inspect the per-worker JSON for debugging.
- **A failed sidecar write does not fail the test run.** Workers log a
  warning to `STDERR` and let the suite finish — your contract assertions
  already passed; sidecar I/O is a CI artifact concern. The exception is a
  baseline-generation run (`GESSO_BASELINE_GENERATE=1`): the worker
  demoted its failures on the promise that the merge unions its sidecar, so
  losing the sidecar fails the worker — otherwise the merge could write an
  incomplete baseline from the remaining workers.
- **Stale sidecars across runs are ignored.** The merge picks one run and
  leaves other runs' files alone; see
  [Stale sidecars](#stale-sidecars-from-earlier-runs). Delete the files the
  NOTE lists by hand when you no longer need them.
- **Worker write failures fail the merge loudly.** When a worker can't
  persist its sidecar, it drops a `failed-<token>-<pid>[.<run-id>].json` marker. The merge
  CLI exits non-zero (`FATAL`) when any markers are present, since a missing
  worker would silently under-count coverage.
- **HTTP `$ref` auto-resolution from the merge CLI.** The CLI calls
  `OpenApiSpecLoader::configure()` with only `spec.base_path` and
  `spec.strip_prefixes` — `allowRemoteRefs` cannot be set via CLI flags. If your
  spec uses HTTP(S) `$ref`, run the merge step from a process that calls
  `OpenApiSpecLoader::configure(..., allowRemoteRefs: true,
  allowedRemoteRefHosts: ['specs.example.com'], ...)` first
  (e.g. a Composer script), or pre-bundle remote refs offline.
