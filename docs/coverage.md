# Coverage Report

After running tests, the PHPUnit extension prints a coverage report. The output format is controlled by `coverage.console_report` in `gesso.php` (or `GESSO_CONSOLE_OUTPUT` environment variable).

Coverage is tracked at **`(method, path, statusCode, contentType)` granularity**: a `GET /v1/pets` test that only exercises `200 application/json` does not count `404` or `application/problem+json` as covered. Per-endpoint markers reflect the resolved state across all declared response definitions:

| Marker | Meaning |
|--------|---------|
| `✓` / `:white_check_mark:` | All declared `(status, content-type)` pairs validated |
| `◐` / `:large_orange_diamond:` | Some pairs validated, others uncovered |
| `!` / `:exclamation:` | Pair is violated: no observation passed validation and at least one failed. It does not count as covered (rows only; the endpoint reads partial) |
| `⚠` / `:warning:` | Pair was skipped (e.g. `5XX` matched a `validation.skip_response_codes` pattern) |
| `✗` / `:x:` | No pair validated for this endpoint |
| `·` / `:information_source:` | Endpoint reached via request-validation but no response asserted |

A response counts as covered when at least one observation of it passed
validation. A response that was checked and only ever failed is `violated`: it
stays out of the response rate, the thresholds and the covered rows of the
[coverage baseline](coverage-baseline.md). The violation
[baseline](baseline.md) does not change this. A failure that selects no media
type, such as a response with an undeclared `Content-Type`, marks every row of
that status that has no passing observation. The console, Markdown and HTML
reports mention violated responses only when there is one.

Specification extensions (`x-` keys) on a Responses Object are not responses and are excluded from the declared set.

Webhook and callback operations are rows too, with their address as the path (`POST #/webhooks/newPet`); see [Webhooks and callbacks](webhooks-and-callbacks.md#coverage).

The report also breaks the coverage rate into two numbers — the strict endpoint rate (all declared responses validated) and the response-level rate (`responseCovered / responseTotal`).

An operation that reaches a [broken `$ref`](supported-features.md) keeps its
row, with `cannot be validated` and the reference error. It counts as not
covered in the endpoint rate. Its responses cannot be read, so they are not in
the response rate. A Path Item that is itself a broken `$ref` has no row, as its
methods are unknown; a warning names it. The SDK figures leave both out.

SDK response exploration is reported separately as **SDK exercise coverage**.
It measures whether eligible JSON response schemas were handed to a generated
SDK decoder; it does not change HTTP validation coverage. A response can be
covered by an HTTP contract assertion but remain unexercised by an SDK, or vice
versa. The `SDK responses` line, and its Markdown, HTML, and JUnit counterparts,
appear only when the run recorded an SDK exercise observation, an
`sdk_exercise` threshold is configured, or the run recorded no HTTP coverage;
the JSON report always includes the SDK figures. See [SDK round-trip testing](sdk-roundtrip.md#sdk-exercise-coverage).

- [Console modes](#console-modes)
- [Unconstrained responses](#unconstrained-responses)
- [Coverage threshold gate](#coverage-threshold-gate)
- Output formats — see [`ci.md`](ci.md#coverage-output-formats), [`coverage-html-output.md`](coverage-html-output.md), [`coverage-json-schema.md`](coverage-json-schema.md)
- Parallel-runner merge — see [`parallel.md`](parallel.md)

## Console modes

### `default` mode (default)

Shows endpoint summary lines only:

```
OpenAPI Contract Test Coverage
==================================================

[front] endpoints: 12/45 fully covered (26.7%), 8 partial, 25 uncovered
        responses: 38/120 covered (31.7%), 4 skipped, 78 uncovered
        SDK responses: 20/24 exercised (83.3%), 4 unexercised
--------------------------------------------------
Legend: ✓=validated  ⚠=skipped  ✗=uncovered  ◐=partial  ·=request-only  *=any/no content-type
  ✓ GET /v1/pets  (3/3 responses)
  ◐ POST /v1/pets  (1/2 responses)
  ◐ DELETE /v1/pets/{petId}  (1/2 responses, 1 skipped)
  ✗ PUT /v1/pets/{petId}  (0/2 responses)
```

> Endpoint markers come from a fixed set: `✓` all-covered, `◐` partial (any combination of validated, skipped, uncovered short of full coverage), `·` request-only, `✗` uncovered. The `⚠` marker is reserved for per-response sub-rows (skipped responses), never for endpoint summary lines.

### `all` mode

Shows endpoint summaries with per-response sub-rows. Sub-row whitespace is illustrative — the renderer pads `statusKey` to 5 chars and `contentTypeKey` to 32 chars. The `5XX` row is skipped because this project sets `validation.skip_response_codes` to `['5\d\d']`:

```
[front] endpoints: 12/45 fully covered (26.7%), 8 partial, 25 uncovered
        responses: 38/120 covered (31.7%), 4 skipped, 78 uncovered
--------------------------------------------------
Legend: ✓=validated  ⚠=skipped  ✗=uncovered  ◐=partial  ·=request-only  *=any/no content-type
  ✓ GET /v1/pets  (3/3 responses)
      ✓ 200    application/json                  [12]
      ✓ 400    application/problem+json          [1]
      ✓ 422    Application/Problem+JSON          [1]
  ◐ POST /v1/pets  (1/2 responses)
      ✓ 201    application/json                  [3]
      ✗ 422    application/problem+json          uncovered
  ◐ DELETE /v1/pets/{petId}  (1/2 responses, 1 skipped)
      ✓ 204    *                                 [2]
      ⚠ 5XX    *                                 skipped: status 503 matched skip pattern 5\d\d
```

### `uncovered_only` mode

Shows sub-rows only for partial / uncovered endpoints, keeping fully-covered ones compact:

```
[front] endpoints: 12/45 fully covered (26.7%), 8 partial, 25 uncovered
        responses: 38/120 covered (31.7%), 4 skipped, 78 uncovered
--------------------------------------------------
Legend: ✓=validated  ⚠=skipped  ✗=uncovered  ◐=partial  ·=request-only  *=any/no content-type
  ✓ GET /v1/pets  (3/3 responses)
  ◐ POST /v1/pets  (1/2 responses)
      ✗ 422    application/problem+json          uncovered
  ✗ PUT /v1/pets/{petId}  (0/2 responses)
      ✗ 200    application/json                  uncovered
      ✗ 404    application/problem+json          uncovered
```

To turn that list into pre-written tests, feed the same run's JSON output to
[`gesso stubs`](stubs.md).

### `active_only` mode

Useful for the local TDD loop with a multi-spec setup (e.g. `spec.names` = `['front', 'store', 'admin']`). Specs that no test in this run touched are collapsed to a single line, so a focused single-test run no longer has to scroll past hundreds of `✗ uncovered` rows for unrelated specs. Specs with at least one validated, violated, skipped, or request-only observation render the same one-line-per-endpoint view as `default`:

```
[front] no test activity (373 endpoints, 894 responses in spec)
[store] no test activity (148 endpoints, 312 responses in spec)

[admin] endpoints: 1/72 fully covered (1.4%), 0 partial, 71 uncovered
        responses: 1/172 covered (0.6%), 0 skipped, 171 uncovered
--------------------------------------------------
Legend: ✓=validated  ⚠=skipped  ✗=uncovered  ◐=partial  ·=request-only  *=any/no content-type
  ✓ GET /v2/admin/early_accesses  (1/1 responses)
  ✗ POST /v2/admin/early_accesses  (0/2 responses)
  ...
```

### `summary` mode

One line for the whole run, summed across specs, ending with the
[threshold gate](#coverage-threshold-gate) status (`off`, `passed`, `failed`,
or `skipped` on a partial run). `SDK` appears when the `SDK responses` line
would, and a run that recorded no HTTP coverage says `HTTP not recorded` in
place of the endpoint and response totals:

```
Gesso coverage: endpoints 12/45 (26.7%, 25 uncovered), responses 38/120 (31.7%, 78 uncovered, 4 skipped), gate passed
```

With violated responses the line reads `…, 4 skipped, 3 violated)`.

When a `#[SkipOpenApi]` test suppressed automatic validation, the line adds
`, N requests skipped by #[SkipOpenApi]` before the gate. It counts HTTP
calls, unlike `N skipped`, which counts responses (see
[below](#skipopenapi-in-the-report)). Under a detected coding agent, a run
that matched [violation baseline](baseline.md) entries adds
`, N violation baseline entries hit` after that, just before the gate: the
distinct entries matched, or on a generation run the entries demoted. A
parallel run reports it only from a generation merge.

When `coverage.console_report` and `GESSO_CONSOLE_OUTPUT` are both unset and
a [coding agent is detected](setup.md#agent-failure-output), `summary` is the
mode; any explicit value wins. A truthy `PAO_FORCE` counts as an agent here,
because [laravel/pao](https://github.com/laravel/pao) then captures stdout
into its `raw` field, unless a truthy `PAO_DISABLE` turns pao off.

Under PHPUnit's JSON output (`phpunit --json`, PHPUnit 13.5+) the report goes
to STDERR, so stdout holds only PHPUnit's JSON document. A failing gate still
exits with status 1, after PHPUnit has written that document; the document's
own `shellExitCode` does not know about the gate.

You can set the mode in `gesso.php`:

```php
'coverage' => ['console_report' => 'uncovered_only'],
```

Or via environment variable (takes priority over `gesso.php`):

```bash
GESSO_CONSOLE_OUTPUT=uncovered_only vendor/bin/phpunit
```

## `#[SkipOpenApi]` in the report

A call whose automatic validation [`#[SkipOpenApi]`](setup.md#opting-out-with-skipopenapi)
suppressed is not a coverage observation, but it is listed, so skipped tests
cannot hide an operation. The report counts calls per operation and per
reason:

```
  ✗ GET /v1/pets/{petId}  (0/2 responses, 3 requests skipped by #[SkipOpenApi])
Skipped by #[SkipOpenApi]: 4 request(s)
  GET /v1/pets/{petId}  x1  (no reason)
  GET /v1/pets/{petId}  x2  legacy shape
  (no matching operation)  x1  OAuth callback
```

- The endpoint line gains `N requests skipped by #[SkipOpenApi]`, and the block
  follows each spec's endpoint list in every mode but `summary`, which
  [counts](#summary-mode) the calls instead.
- In `all` and `uncovered_only`, an uncovered response of an operation that
  only skipped tests reached reads
  `uncovered (operation only reached by #[SkipOpenApi] tests)`.
- A call that matches no operation the coverage report lists (an undocumented
  path, or a `HEAD` / `OPTIONS` call, which coverage does not track) is counted
  under `(no matching operation)` without its path.
- `active_only` treats a spec with skips as active.
- The Markdown report adds a `Skipped by #[SkipOpenApi]` table per spec, and the
  [JSON report](coverage-json-schema.md) has the same counts.
- When every HTTP call was skipped, the reports are still written with the
  skips in them, but the skips are not coverage: the threshold gate, the
  coverage baseline and `GSO406` treat the run as one that recorded no HTTP
  coverage. If no report is written at all, the run (and
  `gesso coverage:merge`) prints the listing on STDERR instead:
  `[Gesso] NOTE: no contract validation ran, but N request(s) were skipped by #[SkipOpenApi]:`.

Only the Laravel `ValidatesOpenApiSchema` trait (and Pest through it) reads the
attribute. Whether a missing reason warns or fails is
[`laravel.require_skip_reason`](setup.md#requiring-a-reason).

## Unconstrained responses

A response row is **unconstrained** when it was validated, but its declared body
schema accepts every JSON value. The row's covered state is unchanged; the
flag only says that the body schema constrains nothing.

A row is flagged when all of these hold:

- A test validated a response that Gesso matched to exactly this row's
  status key and content-type key, compared case-sensitively. A `200` validation that reaches a `2XX` or
  `default` row only through range matching does not flag that row; a
  response that really selects `default` does.
- The content-type key is JSON (`application/json` or a `+json` suffix) or
  `application/x-www-form-urlencoded`, and declares no `itemSchema`.
- The `schema` is omitted, or is an object whose keys are only annotations
  (`description`, `title`, `summary`, `$comment`, `deprecated`, `default`,
  `example`, `examples`, `externalDocs`, `xml`, `readOnly`, `writeOnly`),
  `x-*` extensions, or `additionalProperties: true` / `{}`. A `$ref` counts as
  its target. Gesso never fills in `default`, and enforces `readOnly` /
  `writeOnly` only on properties, so none of these reject a body.

Anything that can reject a value is not unconstrained, including
`{type: object, additionalProperties: true}`, `nullable`, and any
combiner (`allOf`, `anyOf`, `oneOf`). Rows with no content (`*`), non-JSON
media types without a schema, and wildcard keys (`application/*`, `*/*`) are
never flagged. The flag reads the spec as it is loaded when the report is
rendered (or when `gesso coverage:merge` runs), not as it was during the test.

The console prints the count only when it is not zero:

```
[front] endpoints: 12/45 fully covered (26.7%), 8 partial, 25 uncovered
        responses: 38/120 covered (31.7%), 4 skipped, 78 uncovered, 2 unconstrained
  ✓ GET /v1/legacy  (1/1 responses, 1 unconstrained)
      ✓ 200    application/json                  [12] unconstrained
```

`summary` mode adds `, N unconstrained` inside the responses part. The Markdown
report adds `N unconstrained` to the summary line, the endpoint cell, and
`validated (N hits, unconstrained)` to the row; the HTML report adds an `unconstrained`
class and `validated (unconstrained)` to the row; the
[JSON report](coverage-json-schema.md) always carries `response_unconstrained`,
`unconstrained_response_count`, and the per-row `unconstrained` flag. JUnit output is
unchanged.

To fix an unconstrained row, declare the response's shape in the spec. The
[coverage baseline](baseline.md) ignores the flag: it lists only responses the
run did not validate. To fail CI on an unconstrained row, set the
`constrained_response` member of the
[threshold gate](#coverage-threshold-gate) to `100`; with `strict` set to
`false` the gate only warns and the run still exits 0.

## Direct validation

A response is covered when any passing observation matches its row, so one
`200` response marks the `200`, `2XX`, and `default` rows of the same content
type as covered. The validator checked only one of those schemas: the
declaration it selected, an explicit status before a range and a range before
`default`. The JSON report's per-row `directly_validated` says whether a
validation selected this row itself, by the same exact-key rule as the
unconstrained flag above: status key and content-type key compared
case-sensitively. A response sent with a `Content-Type` the operation does not
declare selects no media type and makes no row direct. The flag is not shown
in the console, Markdown, HTML, or JUnit reports. Like the unconstrained flag,
it reads the spec as loaded when the report is rendered.

[`gesso coverage:gate --require-direct-validation`](coverage-gate.md#stricter-checks)
uses it to fail a changed response that was covered only through another
declaration.

## Schema branches

A response row can be covered while a whole side of its schema never was: a
`nickname` declared as `string | null` that every test response returned as a
string has never had its `null` side checked. With `coverage.schema_branches`
set to `true` in `gesso.php` (it is off by default), every response body the
validator accepts is walked against its schema, and the report names each
location with an outcome no response showed:

```
Schema branches: 5 of 41 observed location(s) have an outcome no response showed
  GET /v1/pets  200  application/json
    /properties/data/items  array: never empty
    /properties/data/items/properties/nickname/type  nullable: never null
    /properties/next_cursor  property: never present
    /properties/owner/type  nullable: never non-null
    /properties/payment/oneOf  oneOf: never 2
    /properties/status/enum  enum: never "archived", "draft"
  3 reached location(s) not judged: no response or counterfactual showed their other outcome
  1 location(s) incomplete: the proof budget ran out, a probe failed, or a worker does not record the kind
```

Six kinds of location are recorded:

| Kind | Location | Outcomes |
|---|---|---|
| `nullable` | `<node>/nullable` for an OpenAPI 3.0 `nullable: true`; `<node>/type` for a 3.1 / 3.2 `type` list that holds `"null"` | `null`, `non_null` |
| `array` | `<node>/items` of an array node that declares `items` (a schema or a boolean) | `empty`, `non_empty` |
| `property` | `<node>/properties/<name>` of each declared property the node does not list in `required` | `present`, `absent` |
| `enum` | `<node>/enum` of a node whose `enum` is a non-empty list | the JSON text of each declared value: `"draft"`, `1`, `null` |
| `oneOf`, `anyOf` | `<node>/oneOf`, `<node>/anyOf` of a union of two or more branches (see below) | the index of each branch: `0`, `1`, … |

`<node>` is the schema pointer relative to the media-type schema; items of a
list share one `/items` pointer. For an array with `prefixItems`, the `array`
row at `<node>/items` is about the length of the whole array, not about which
elements `items` validated.

An `array` or `property` outcome is listed as unseen only when it is proven
possible: a copy of an accepted body, changed at that one place to show the
other outcome, passes the same whole-body validation. The property is removed
or the array replaced by `[]`; or the property is set, or the array replaced
by a one-element list, with a candidate value: the first `const`, `enum[0]`,
`default` or `example` the schema declares, then the zero value of its `type`
(`""`, `0`, `false`, `[]`, `{}`, or `null` without a type). A string whose
`format` rejects `""` gets a sample value of that format instead:
`1970-01-01` (`date`), `00:00:00Z` (`time`), `1970-01-01T00:00:00Z`
(`date-time`), `P1D` (`duration`), `https://example.com/` (`uri`, `iri`),
`192.0.2.1` (`ipv4`), `2001:db8::1` (`ipv6`), `example.com` (`hostname`,
`idn-hostname`), `00000000-0000-4000-8000-000000000000` (`uuid`),
`a@example.com` (`email`, `idn-email`) or `0` (`relative-json-pointer`). The
zero value or sample is tried only when the schema has no keyword that could
reject it (`pattern`, `minimum`, `minLength`, `required`, `writeOnly`, …), and
a sample only when it fits `maxLength`, because a proof that fails is retried
on every response. So a property that `not: {}`, `writeOnly`,
`dependentRequired` or `minProperties` keeps present or absent is never
reported as a gap. A location whose other outcome was never shown or proven is
counted as "not judged" instead. The first instance of a location in a body
is tried, and a proof that throws proves nothing. When the first instance of
a property cannot be proven, it is tried once more on the first of the next
three instances (list items, say) whose object has a different set of keys:
with `dependentRequired: {a: [b]}` on list items,
`[{"a": 1, "b": 1}, {"b": 2}]` proves `b` absent on the second item. A
property whose other instances have the same keys as the first, or differ only
after the fourth instance, is not retried, and arrays are never retried.

These proofs share a budget of 100 whole-body validations per body
(`STRUCTURE_PROOF_BUDGET`), one per candidate value, charged in walk order,
first instances before retries, whatever earlier responses showed, so a sequential run and the same work
split across workers try the same locations. A location the budget cannot pay
for is not judged by that body. So in a body with more than 100 optional
properties and arrays whose other outcome it does not show, the ones past the
budget stay "not judged" even when they could be proven; another body that
shows fewer such locations can still judge them.

An `enum` value is listed as unseen only when the first instance in a body,
replaced by that value, passes the same whole-body validation, so a value the
schema rules out anyway (`type: integer` next to `enum: [1, "1"]`, or a
`maxLength` that `"bb"` exceeds) is never listed. Values are compared as the
validator compares them: `1` equals `1.0` and `-0.0` equals `0`, and the
outcome is named after the first such declared value. A declared `null` is a
value; the `null` that OpenAPI 3.0 accepts through `nullable: true` without
declaring it is not, so a response returning it records nothing. These proofs
share a budget: at most 32 whole-body validations per body
(`PROOF_BUDGET`), charged in walk order and declaration order. A row the
budget leaves unfinished, or whose proof threw, is counted as incomplete and
never listed as "never", so an `enum` of more than 33 values is always
incomplete. `array` and `property` proofs have their own budget, above, and
`nullable` rows need no proof.

A `oneOf` / `anyOf` branch is seen when an instance matches that branch and no
other. Which branches an instance matches is found by validating it against
each branch on its own, so a union is recorded only where that gives the
answer the whole schema gave:

- the node has none of the keywords that stop the walk (listed below) besides
  `oneOf` and `anyOf`, so no `discriminator` narrows the branches;
- no branch contains `$ref`, `$dynamicRef`, `$recursiveRef`, `$id`,
  `$anchor`, `$dynamicAnchor`, `$recursiveAnchor`, `discriminator` or `$data`
  anywhere inside it;
- each branch is a schema or a boolean. Boolean branches are decided without
  a validation, and in OpenAPI 3.1 / 3.2 a branch is validated in the
  `$schema` dialect declared nearest above it.

In a recursive schema, branches are recorded down to the first reference back
to a schema already on the way; what is below it has no rows of its own. A
`$ref` to such a schema is the only one left in a loaded spec, so a union with
one anywhere inside a branch is not recorded.

An instance that matches several branches, or none, records nothing; so does
the `null` that OpenAPI 3.0 accepts through `nullable: true` on a union node
without a `type`. A branch is listed as unseen only when the first instance in
a body, replaced by a candidate value of that branch (as for `property`), matches that
branch alone and passes the whole-body validation. So in
`oneOf: [{type: number}, {type: integer}]`, where every integer matches both
branches, the integer branch is never listed. These proofs share
`PROOF_BUDGET` with `enum`. The branch validations share a second budget of
512 per body (`PROBE_BUDGET`). Both are charged in walk order, whatever earlier
responses showed: one validation per schema branch for each instance, and for
each candidate value of a branch not yet seen in the body, one whole-body
validation and one validation per schema branch; a union row the budget leaves undecided, or whose
validation threw, is incomplete.

- A property counts as `null` or not only when it is present. An absent
  property says nothing about `null`, so a response that leaves `nickname`
  out keeps the `nullable` row.
- A property listed in `required`, and an array with an integer `minItems` of
  1 or more, has no row.
- Only accepted JSON bodies count. A failing response, a status skipped by
  `validation.skip_response_codes`, a media type without a schema, a form body
  and an OpenAPI 3.2 `itemSchema` stream are not observed. A root schema that
  allows both an object and an array is recorded as the type the body was
  validated as.
- Validating the same decoded object twice can count a `default` the first
  validation wrote into it as a sent `null`
  ([#860](https://github.com/studio-design/gesso/issues/860)).
- The block follows each spec's endpoint list in every console mode but
  `summary`, and lists at most 20 rows; the
  [JSON report](coverage-json-schema.md#schema-branches) has all of them.
  Each row names at most five outcomes, then `(+N more)`; `enum` values are
  shown as declared. Incomplete locations are only counted, on their own line.
  When every observed location showed every outcome it reads
  `Schema branches: all N observed location(s) showed every outcome`,
  `Schema branches: no observed location could be judged` when every reached
  location is unjudged, and `Schema branches: no schema location observed`
  when nothing was recorded.
- Parallel workers export their observations in the sidecar and
  `gesso coverage:merge` unions them: a location one worker saw as `null` and
  another as a string is seen both ways, and an outcome one worker proved
  counts for all. See [Parallel](parallel.md#sidecar-compatibility).
- It reports and never gates. There is no percentage and no threshold.

The walk follows plain `properties` and schema-form `items` only, and skips a
location when one side may be impossible by the schema itself, because there
"never null" would describe the schema rather than a gap in the tests:

- a node with `allOf`, `anyOf`, `oneOf`, `not`, `if` / `then` / `else`,
  `dependentSchemas`, `patternProperties`, `contains` / `minContains` /
  `maxContains`, `discriminator` or `const`, and everything below it (an
  `enum` node, and a `oneOf` / `anyOf` node that meets the conditions above,
  gets its own row, and nothing below it is walked).
  The check runs on the schema after reference resolution. An OpenAPI 3.1 /
  3.2 `$ref` with sibling keywords usually resolves to one merged schema,
  which is walked; only when the siblings cannot be merged without changing
  their meaning are they kept as an `allOf` branch, and then the node is
  skipped. The node itself can still be an optional property of its parent;
- a `null` that comes from an `anyOf` / `oneOf` branch rather than from
  `nullable` or the `type` list;
- anything below an array with `prefixItems`, and tuple-form `items`;
- properties only `patternProperties` or `additionalProperties` allow;
- an OpenAPI 3.0 `nullable: true` without a `type`, and a 3.1 `type` list that
  holds only `"null"`.

Recording copies and walks each accepted body. It also validates a changed
copy of the whole body for each optional property or array whose other
outcome the response has not shown or proven yet, and again on every response
while a candidate keeps failing (an invalid `example`, or a constraint from
elsewhere in the schema). A property is never added to an object already at its
`maxProperties`, which would always fail. Optional properties and arrays add
at most `STRUCTURE_PROOF_BUDGET` (100) such validations per body, `enum` values and union branches
add at most `PROOF_BUDGET` (32) such validations per body, and union branches
at most `PROBE_BUDGET` (512) validations of one instance against one branch. With the setting off the validator
does no extra work. See the [benchmark](benchmarks/schema-branches.md).

## Test index

With `coverage.test_index` set to `true` in `gesso.php` (it is off by
default), the [JSON report](coverage-json-schema.md#test-index) lists, for
each declared response, the PHPUnit test methods that validated it. After a
spec edit, [`coverage:gate`](coverage-gate.md) names the changed responses and
the index names the tests to rerun first; see the
[recipe](recipes/focused-rerun.md).

- A response is indexed under the declaration it was validated against: a
  `201` validated against `2XX` is listed under `2XX` only, and a `403`
  validated against `default` under `default` only. A failing validation is
  indexed; a skipped one (`validation.skip_response_codes`), a status or a media type the
  spec does not declare are not.
- A test is its class and method. Data set names and arguments are never
  recorded, since they can carry request data; `data_provider` says the
  method has a data provider, so its rerun has to select every data set.
  Repeated calls, `--repeat` and data sets each list the method once.
- A response keeps at most 20 tests, the first in class and method order; the
  entry and the block then say `truncated: true`.
- Validations outside a test method (`setUpBeforeClass()`,
  `tearDownAfterClass()`) are counted in `observations_without_test` and not
  attributed.
- A test that runs in its own process (`#[RunInSeparateProcess]`,
  `processIsolation`) is indexed on PHPUnit 13.4 and later. Before that its
  process cannot report back, and the index leaves it out without a notice.
  PHPUnit runs the class hooks for such a test alone, inside it, so what they
  validate is attributed to it. A PHPT test has no class and method, so it is
  never indexed.
- Only the automatic recording of the validators and framework adapters is
  indexed; a manual `recordResponseOn()` call is not.
- Parallel workers export the index in their sidecar and
  `gesso coverage:merge` unions it; `workers_missing` counts workers that
  carried none. See [Parallel](parallel.md#sidecar-compatibility).
- It appears in the JSON report only. A partial run (`--filter`, `--group`,
  …) writes no report, so the index is always the last full run's: the one
  at `generated_at`. A test renamed or removed since then selects nothing.
- It reports and never gates.

With the setting off the slot stays empty, and the validator adds one null check per response. See the
[benchmark](benchmarks/test-index.md).

## Coverage threshold gate

Optional CI gate that fails the run when contract or SDK exercise coverage drops below a configured percentage, like [Pest's `--min`](https://pestphp.com/docs/test-coverage#content-minimum-threshold-enforcement) does for code coverage. All metrics are aggregated across every spec listed in `spec.names`. The thresholds are the members of `coverage.min_coverage` in `gesso.php`:

- `endpoint` — percentage of endpoints with **all** declared `(status, content-type)` pairs validated.
- `response` — percentage of `(method, path, status, content-type)` rows validated (the same rate the report calls "responses covered"). Violated rows do not count; a miss then says how many there are.
- `sdk_exercise` — percentage of eligible JSON response schemas for which an SDK decoder callback was attempted.
- `constrained_response` — percentage of validated response rows that are not
  [unconstrained](#unconstrained-responses). `100` fails on any unconstrained
  row. Unlike the other members, the percentage is rounded down. A miss is
  reported as `GSO410`.

An incomplete percentage never reads `100%`: 1,999 of 2,000 responses are
`99.9%`, so a threshold of `100` fails on a single missing one.

The `constrained_response` denominator is the validated rows, not every
declared row, so it does not overlap with `response`. A run that validated no
row passes it; add `'response' => 1` to also require at least one validated
response.

The SDK denominator includes resolved JSON-compatible response media types
with a schema. It excludes no-content responses, non-JSON media types, missing
or non-JSON schemas, and OpenAPI 3.2 `itemSchema` streaming responses. A
configured SDK gate fails as unevaluable when that denominator is empty.

Setting a threshold is enough: a miss fails the run with exit 1. Set `'strict' => false` to only warn: a miss then prints `[OpenAPI Coverage] WARN: …` to stderr and the run exits 0. The exit comes after PHPUnit has printed its own result, so the summary can read `OK` while the run exits 1.

> To stop coverage from *regressing*, prefer the
> [coverage baseline](coverage-baseline.md): it gates the set of uncovered
> responses instead of a percentage, so there is no threshold to keep raising
> by hand, documenting a new response cannot fail an unrelated PR, and a
> failure names the offending rows. To gate only what the pull request
> actually touched, add the
> [spec patch coverage gate](coverage-gate.md).

```php
// gesso.php
return [
    'spec' => ['base_path' => 'openapi/bundled', 'names' => ['front', 'admin']],
    'coverage' => [
        'min_coverage' => [
            'endpoint' => 80,      // percent, optional
            'response' => 60,      // percent, optional
            'sdk_exercise' => 100, // percent, optional
            'constrained_response' => 100, // percent, optional
            'strict' => true,      // the default; false → warn-only
        ],
    ],
];
```

Failure looks like:

```text
[OpenAPI Coverage] FAIL: [GSO402] endpoint coverage 67.4% < threshold 80%.
                         response coverage 71.2% (>= 60%, ok).
                         [GSO410] constrained response coverage 83.3% < threshold 100%.
                         [GSO402] SDK exercise coverage 83.3% < threshold 100%.
```

A value in `gesso.php` that is out of range or not a number stops the run (`GSO901`). So does such a value in `coverage:merge --min-coverage`, unless `strict=false`: the merge then prints a `WARNING` and skips that gate.

On a partial run (`--filter`, `--testsuite`, path args, …) the gate is skipped with a one-line NOTE instead of evaluating — a subset cannot prove a suite-wide coverage rate. See [Partial test runs](ci.md#partial-test-runs-filter-testsuite-path-args) for details.

For paratest / `pest --parallel`, the merge CLI accepts the same options as flags:

```bash
vendor/bin/gesso coverage:merge \
    --spec-base-path=openapi/bundled \
    --spec-name=front,admin \
    --min-coverage="endpoint=80,response=60,sdk_exercise=100,constrained_response=100"
```

A miss exits 1 here too; add `strict=false` to only warn. The merge cannot
tell that the workers ran a subset of the suite, so it evaluates the thresholds
after a filtered parallel run as well: pass `--min-coverage="strict=false"`
there.

The parallel strict SDK gate also requires every worker sidecar to contain SDK
exercise state. A mixed old/new worker fleet is incomplete evidence and fails;
warn-only mode reports the missing-worker count and evaluates the available
observations.
