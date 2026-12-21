# Rerun the tests behind a changed response

After you edit one response in the spec, [`coverage:gate`](../coverage-gate.md)
tells you which declared responses changed. With the
[test index](../coverage.md#test-index) on, the last full run's JSON report
also says which PHPUnit test methods validated each of them, so you can rerun
those first instead of the whole suite.

A shortlist is a local aid. An empty result, or a passing subset, says nothing
about the full suite: run it before you merge.

## 1. Record the index in a full run

```php
// gesso.php
return [
    // ...
    'coverage' => [
        'report_output' => ['json' => 'build/coverage.json'],
        'test_index' => true,
    ],
];
```

```bash
vendor/bin/phpunit
```

`build/coverage.json` now has `specs.<name>.test_index`. A run with
`--filter`, `--group` or another subset does not overwrite it, so the index
stays the one from the last full run (its `generated_at`).

## 2. Find the tests for the changed responses

```bash
git show origin/main:openapi.json > /tmp/base.json

vendor/bin/gesso coverage:gate --base-spec=/tmp/base.json --spec=openapi.json \
  --coverage=build/coverage.json --format=json --output-file=build/gate.json

jq -e --arg spec openapi '.specs[$spec].test_index
  | . != null and .truncated == false and .workers_missing == 0' build/coverage.json \
  || echo "The index is missing, truncated or partial: run the full suite."

filter=$(jq -r --arg spec openapi --slurpfile gate build/gate.json '
  [$gate[0].operations[] as $op | $op.responses[] | select(.change != "removed")
    | "\($op.endpoint) \(.status) \(.content_type)"] as $changed
  | [.specs[$spec].test_index.entries[]
      | select("\(.endpoint) \(.status_key) \(.content_type_key)" | IN($changed[]))
      | .tests[] | "\(.class)::\(.method)" | gsub("\\\\"; "\\\\")]
  | unique
  | if . == [] then empty else "^(" + join("|") + ")( with data set .*)?$" end
' build/coverage.json)
```

The gate exits `1` when a changed response has no test at all; it still writes
`build/gate.json`. Each changed `(endpoint, status, content_type)` is matched
against an index entry's `(endpoint, status_key, content_type_key)`: both
name the declared response, so a `201` validated against `2XX` is found under
`2XX`.

## 3. Rerun them

```bash
if [ -n "$filter" ]; then
  vendor/bin/phpunit --filter "$filter"
else
  echo "No indexed test validated a changed response: run the full suite."
fi
```

`--filter` takes a regular expression over `Class::method`, and PHPUnit names
each data set `Class::method with data set …`, so the trailing group reruns
every data set of a data provider test. The index never stores data set names
or arguments, only the `data_provider` flag.

`--run-test-id Class::method` also selects one test, on a PHPUnit whose
`phpunit --help` lists it, but only a test with `data_provider: false`: a data
provider test's ids end in `#0`, `#1`, … and `Class::method` alone selects
nothing. `--filter` works on every supported PHPUnit.

## When the shortlist is not enough

- `truncated: true`: a response was validated by more than 20 test methods,
  and only the first 20 in class and method order are listed.
- `workers_missing` above `0`: a merged parallel run had workers without the
  index.
- `observations_without_test` above `0`: some validations ran outside a test
  method, in `setUpBeforeClass()` or `tearDownAfterClass()`, and are not
  attributed.
- PHPT tests are not in the index, and before PHPUnit 13.4 neither are tests
  that run in a separate process (`#[RunInSeparateProcess]`,
  `processIsolation`).
- The spec or the tests changed since `generated_at`: a rerun that selects 0
  tests usually means a listed test was renamed or removed. Run the full suite
  to refresh the index.

## For a coding agent

```text
After editing the OpenAPI spec:
1. Run the gate and the two jq commands from docs/recipes/focused-rerun.md.
2. If the first jq prints the "run the full suite" line, or the filter is
   empty, run the full suite and stop here.
3. Otherwise run `vendor/bin/phpunit --filter "$filter"` and fix what fails.
4. Before you report the work as done, run the full suite. A passing subset
   is not evidence that the suite passes.
```
