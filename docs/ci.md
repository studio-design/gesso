# CI Integration

- [GitHub Actions Step Summary](#github-actions-step-summary)
- [Markdown output file](#markdown-output-file)
- [Coverage output formats](#coverage-output-formats)
- [Spec patch coverage gate](#spec-patch-coverage-gate)

## GitHub Actions Step Summary

When running in GitHub Actions, the extension **automatically** detects the `GITHUB_STEP_SUMMARY` environment variable and appends a Markdown coverage report to the job summary. No configuration needed.

> **Note:** Both features are independent — when running in GitHub Actions with `coverage.report_output['markdown']` configured, the Markdown report is written to both the file and the Step Summary.

## Markdown output file

Set `coverage.report_output['markdown']` in the root `gesso.php` to write a Markdown report to a file. This is useful for posting coverage as a PR comment:

```php
// gesso.php
return [
    'spec' => ['base_path' => 'openapi/bundled', 'names' => ['front', 'admin']],
    'coverage' => ['report_output' => ['markdown' => 'coverage-report.md']],
];
```

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

You can also use the `GESSO_CONSOLE_OUTPUT` environment variable in CI to show uncovered endpoints in the job log:

```yaml
- name: Run tests (show uncovered endpoints)
  run: vendor/bin/phpunit
  env:
    GESSO_CONSOLE_OUTPUT: uncovered_only
```

Example GitHub Actions workflow step to post the report as a PR comment:

```yaml
- name: Run tests
  run: vendor/bin/phpunit

- name: Post coverage comment
  if: github.event_name == 'pull_request' && hashFiles('coverage-report.md') != ''
  uses: marocchino/sticky-pull-request-comment@v2
  with:
    path: coverage-report.md
```

## Coverage output formats

In addition to the Markdown report (`report_output['markdown']`), the extension can emit
three additional formats from the same test run. All four are independent:
setting any combination writes every configured format, and a write failure
on one format does not block the others (subscriber emits a `WARNING`, the
merge CLI emits `FATAL` and exits non-zero).

| Format | `coverage.report_output` key / Flag | When to use | Reference |
|---|---|---|---|
| Markdown | `markdown` / `--output-file` | PR comments, GitHub Step Summary | (above) |
| JUnit XML | `junit` / `--report=junit:<path>` | CI test-report tabs (GitLab CI, Jenkins, SonarQube, Bitrise, CircleCI) | — |
| JSON | `json` / `--report=json:<path>` | Custom dashboards, scripted gating, analytics pipelines | [`coverage-json-schema.md`](coverage-json-schema.md) |
| HTML | `html` / `--report=html:<path>` | Self-contained artifact for human review (PR comments, CI artifact preview, offline inspection) | [`coverage-html-output.md`](coverage-html-output.md) |

Example: write every format from one PHPUnit run:

```php
// gesso.php
return [
    'spec' => ['base_path' => 'openapi/bundled', 'names' => ['front', 'admin']],
    'coverage' => [
        'report_output' => [
            'markdown' => 'build/coverage.md',
            'junit' => 'build/coverage.junit.xml',
            'json' => 'build/coverage.json',
            'html' => 'build/coverage.html',
        ],
    ],
];
```

Same idea from the paratest merge CLI (with a `gesso.php` that declares these
paths, plain `vendor/bin/gesso coverage:merge` is enough):

```bash
vendor/bin/gesso coverage:merge \
  --spec-base-path=openapi/bundled \
  --spec-name=front,admin \
  --output-file=build/coverage.md \
  --report=junit:build/coverage.junit.xml \
  --report=json:build/coverage.json \
  --report=html:build/coverage.html
```

> **Note:** `GITHUB_STEP_SUMMARY` is Markdown-only by design — GitHub renders
> the file as Markdown, so an HTML/JUnit/JSON payload would be escaped. Use
> the per-format keys above for artifact uploads and `report_output['markdown']` /
> `github_step_summary` for the in-PR summary.

## Baseline growth

Stale-entry checks keep a baseline from holding entries it no longer needs,
but nothing in a test run stops a pull request from adding entries.
`gesso baseline:diff` compares the baseline file with the base branch's copy
and fails when entries were added. The step is in
[Violation baseline](baseline.md#stopping-the-baseline-from-growing) and
[Coverage baseline](coverage-baseline.md#stopping-the-baseline-from-growing).

## Recorded traffic check

`gesso traffic:check` replays the exchanges the suite recorded under
`coverage.traffic_dir` against the base branch's spec and fails when one it
accepted no longer holds. [Recorded traffic check](traffic-check.md#in-ci)
has both workflows: record and check in the same job, or replay the traffic
`main` recorded.

## Spec patch coverage gate

`gesso coverage:gate` fails the build when a pull request changes an operation
that no test exercises — see [Spec patch coverage gate](coverage-gate.md) for
the full behaviour and exit codes.

It needs the base branch's copy of the spec **including whatever that copy
`$ref`s**: the gate resolves local references relative to the base document's
own directory, exactly like the runtime loader. Materialise the base revision
as a `git worktree` rather than redirecting a single `git show`, so a split
spec (`root.yaml` → `./schemas/*.yaml`) resolves there too:

```yaml
name: Spec patch coverage

on: pull_request

jobs:
  gate:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
        with:
          fetch-depth: 0

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.3'

      - run: composer install --prefer-dist --no-progress

      - name: Run tests with JSON coverage
        run: vendor/bin/phpunit

      - name: Check out the base spec tree
        run: |
          git fetch --no-tags origin "${{ github.base_ref }}"
          git worktree add "${RUNNER_TEMP}/base" FETCH_HEAD

      - name: Gate the changed operations
        run: |
          set -o pipefail
          vendor/bin/gesso coverage:gate \
            --base-spec="${RUNNER_TEMP}/base/openapi.json" \
            --spec=openapi.json \
            --coverage=build/coverage.json \
            --format=markdown | tee -a "${GITHUB_STEP_SUMMARY}"
```

The PHPUnit run must emit `build/coverage.json`; set
`coverage.report_output['json']` in `gesso.php` (or `coverage:merge --report=json:<path>` for parallel runs) as shown in
[Coverage output formats](#coverage-output-formats).

> **Note:** `set -o pipefail` is required. GitHub Actions runs `run:` blocks
> under `bash -e` without it, so the step would take `tee`'s exit code and the
> gate's failure would be swallowed.

A single-file spec with no local `$ref` needs no worktree —
<code v-pre>git show "origin/${{ github.base_ref }}:openapi.json" > "${RUNNER_TEMP}/base.json"</code>
is enough. If you already publish a bundled artifact, point `--base-spec` at
the base branch's bundle instead.

## Partial test runs (filter, testsuite, path args)

If you commit your coverage doc to the repo (e.g. `docs/openapi-coverage.md`
under `coverage.report_output.markdown`), running a subset of the suite locally is no longer a
hazard: when the extension detects a partial run, **every persistent
coverage artifact write is skipped** and a single stderr `WARNING` lists
which targets were skipped.

A run is treated as partial when any of these PHPUnit selection signals
are active (mirrors PHPUnit's own filter set plus the `TestSuiteBuilder`-
stage selections that bypass the `TestSuite\Filtered` event):

- positional path arguments (`phpunit tests/Feature/Foo/`)
- `--filter` / `--exclude-filter`
- `--group` / `--exclude-group`
- `--testsuite` / `--exclude-testsuite`
- `--covers` / `--uses`
- `--requires-php-extension`
- PHPUnit 13: `--test-files-file`, `--run-test-id`, `--test-id-filter-file`

Skipped artifacts: every file under `coverage.report_output`, and
`GITHUB_STEP_SUMMARY`. Console rendering still prints
(it's transient, scoped to your terminal). The optional coverage threshold
gate (`coverage.min_coverage`) is also skipped —
a subset cannot prove a suite-wide coverage rate, so evaluating it would
fail every suite-selecting run (issue #438). A one-line NOTE names the
selection signal, like the one of the
[strict required](strict-required.md#partial-run-skipping) gate:

```text
[Gesso] NOTE: the coverage threshold gate is skipped on partial runs
(--testsuite) because a subset cannot prove a suite-wide coverage rate.
Run the full suite to evaluate the gate.
```

The [coverage baseline](coverage-baseline.md) gate is skipped on the same
signals, for the same reason, and additionally on any run that did not
complete cleanly.

This means a CI matrix that shards by `--testsuite` can keep the gate
configured in the shared `gesso.php`: shard jobs skip it, and only a
full-suite run (or the `coverage:merge` step for parallel runs) evaluates
it. If a `--testsuite` selection *is* your canonical full run, see the
`default_testsuite_as_full` opt-in below. To evaluate the gate once for the
whole matrix instead of running the suite twice, have each shard export its
slice with `GESSO_SIDECAR_TOKEN` and merge them — see
[Sharded CI jobs](parallel.md#sharded-ci-jobs).

```text
$ vendor/bin/phpunit --filter UserTest
# … console summary prints as usual …
[OpenAPI Coverage] WARNING: Skipping coverage.report_output.markdown,
coverage.report_output.junit write because PHPUnit is running a partial
subset (--filter). Coverage reports are not written on partial runs to avoid overwriting persistent docs with
subset data. Re-run the full suite to refresh.
```

Exporting processes are unaffected — a paratest worker (`TEST_TOKEN` set) or
a CI shard (`GESSO_SIDECAR_TOKEN` set) always writes its sidecar so the merge
CLI can aggregate. The persistent-write skip only fires on the sequential (or
merge) rendering path.

### default_testsuite_as_full opt-in

If your `phpunit.xml` declares `defaultTestSuite`, PHPUnit puts that name into
`Configuration::includeTestSuites()` even when you run `phpunit` without
arguments. The run you regard as the full one then counts as a partial run
with `--testsuite`, and the threshold gate, the
[strict required](strict-required.md) gate and the reports are skipped.

If that test suite is your full run, say so in `gesso.php`:

```php
// gesso.php
return [
    'phpunit' => ['default_testsuite_as_full' => true],
    'strict' => ['required' => ['run' => 'warn']],
];
```

How it behaves:

- It cancels the partial signal of `--testsuite` only when
  `includeTestSuites()` is exactly `[defaultTestSuite]`. Another selection,
  such as `--testsuite=Other`, and every other signal (`--filter`, a path
  argument, …) still make the run partial.
- The files under `coverage.report_output` are written too. Turn it on only if
  you accept reports without the test suites that `defaultTestSuite` leaves
  out, such as integration tests that run in another job.
- If it is `true` and `defaultTestSuite` is missing or empty, the opt-in has no
  effect. The extension then prints a WARNING on stderr, and the run continues.
