# Coverage JSON Schema

`studio-design/gesso` can emit machine-readable coverage
output via `coverage.report_output['json']` in `gesso.php` or the
`--report=json:<path>` flag on `gesso coverage:merge`. This page documents the
schema so downstream consumers (custom dashboards, contract-coverage
analytics, scripted gating) can rely on a stable shape.

A sample document is committed at [`samples/coverage.json`](samples/coverage.json).
The JSON Schema is [`schemas/coverage.v3.schema.json`](schemas/coverage.v3.schema.json); see
[JSON Schemas](cli.md#json-schemas).

## Top level

| Field | Type | Description |
|-------|------|-------------|
| `schema_version` | `integer` | Bumped on incompatible contract changes. The current version is `3`. Consumers SHOULD reject unknown values. |
| `generated_at` | `string` | ISO-8601 timestamp (`DateTimeImmutable::ATOM`) for when the document was rendered. |
| `tool` | `object` | `{ "name": "studio-design/gesso", "version": "<installed version or 'unknown'>" }`. The version is the release tag without its leading `v` (`3.0.0`, `3.0.0-beta.1`), or the branch name for a branch install (`dev-main`); see [Installed version](cli.md#installed-version). Useful for downstream consumers diagnosing format drift. `"unknown"` is emitted when Composer's `InstalledVersions` metadata is unavailable (e.g. running from a vendored checkout without `composer install`, or `replace`d in a parent project); the field is always a string so downstream JSON schema validators do not need a nullable type. |
| `aggregate` | `object` | Rollup across every spec in the document. Lets consumers read one "total" without re-summing. See [aggregate fields](#aggregate-fields). |
| `specs` | `object` | Keyed by spec name, always an object. Reports from 2.3.0 through 3.0.0-beta.3 encode spec names that are exactly `"0"`, `"1"`, … in that order as an array of the same values instead ([#871](https://github.com/studio-design/gesso/issues/871)). Each value is `{ "aggregates": …, "endpoints": [...], "unmatched_attribute_skips": [...], "sdk_exercise": … }`. `unmatched_attribute_skips` lists the [attribute skips](#attribute-skip) of calls that matched no operation the report lists. A run with `coverage.schema_branches` on adds [`schema_branches`](#schema-branches), and one with `coverage.spec_digest` on adds [`spec_digest`](#spec-digest); a run that evaluated `strict.required.run` or `strict.additional_properties.run` adds [`strict_required` / `strict_additional_properties`](#strict-findings), and one with `coverage.test_index` on adds [`test_index`](#test-index). |

## Aggregate fields

The following HTTP-validation fields are used at the top level and in
`specs.<name>.aggregates`.

| Field | Type | Description |
|-------|------|-------------|
| `endpoint_total` | `integer` | Total declared `(method, path)` endpoints in the spec(s), webhook and callback operations included. |
| `endpoint_fully_covered` | `integer` | Endpoints where every declared `(status, content-type)` response pair was validated. |
| `endpoint_partial` | `integer` | Endpoints where at least one response was validated and at least one was not. |
| `endpoint_uncovered` | `integer` | Endpoints with no validated, violated or skipped responses. |
| `endpoint_request_only` | `integer` | Endpoints where a request reached the endpoint but no response definitions matched (request-only observations). |
| `response_total` | `integer` | Total declared `(status, content-type)` pairs. |
| `response_covered` | `integer` | Pairs validated by at least one test. |
| `response_skipped` | `integer` | Pairs reconciled to a skip (e.g. a status matched a configured skip pattern). |
| `response_violated` | `integer` | Pairs checked by at least one test and passed by none. Not part of `response_covered`. |
| `response_uncovered` | `integer` | Pairs with no observation. |
| `response_unconstrained` | `integer` | Covered pairs validated only against a body schema that accepts every JSON value. A subset of `response_covered`. See [Unconstrained responses](coverage.md#unconstrained-responses). |
| `attribute_skipped_requests` | `integer` | HTTP calls whose automatic validation [`#[SkipOpenApi]`](coverage.md#skipopenapi-in-the-report) suppressed, matched to an operation or not. Not a coverage observation: no response count above includes them. |

The top-level `aggregate` additionally contains `sdk_exercise`, with
`response_total`, `response_exercised`, and `response_unexercised` rolled up
across all specs. Per-spec SDK details live at
`specs.<name>.sdk_exercise` rather than inside the HTTP `aggregates` object.

## Endpoint

Each entry in `specs.<name>.endpoints` has this shape:

| Field | Type | Description |
|-------|------|-------------|
| `endpoint` | `string` | `"{METHOD} {path}"`, e.g. `"GET /v1/pets"`. |
| `method` | `string` | HTTP method, uppercase. |
| `path` | `string` | Spec path template (e.g. `/v1/pets/{petId}`), not a concrete request path. For a webhook or callback operation, its address (e.g. `#/webhooks/newPet`, see [Webhooks and callbacks](webhooks-and-callbacks.md#addresses)). |
| `operation_id` | `string \| null` | OpenAPI `operationId` if declared. |
| `endpoint_state` | `string` | One of `"all-covered"`, `"partial"`, `"uncovered"`, `"request-only"`. Namespaced (not just `"state"`) to avoid value-string collision with `response_state`. |
| `request_reached` | `boolean` | Whether a request hook fired for this endpoint during the run. |
| `responses` | `array` | Per `(status, content-type)` rows. See [Response row](#response-row). |
| `covered_response_count` | `integer` | Convenience count: how many of `responses` reached state `"validated"`. |
| `skipped_response_count` | `integer` | How many of `responses` reached state `"skipped"`. |
| `violated_response_count` | `integer` | How many of `responses` reached state `"violated"`. |
| `unconstrained_response_count` | `integer` | How many of `responses` have `unconstrained: true`. |
| `total_response_count` | `integer` | Length of `responses` — included for ergonomics so consumers do not have to count. |
| `unexpected_observations` | `array` | Observations whose `(status, content-type)` pair is not declared in the spec. See [Unexpected observation](#unexpected-observation). |
| `attribute_skipped_requests` | `integer` | Calls to this operation whose automatic validation `#[SkipOpenApi]` suppressed. |
| `attribute_skips` | `array` | The same calls per reason. See [Attribute skip](#attribute-skip). |
| `spec_error` | `string` | Only on an operation that reaches a [broken `$ref`](supported-features.md): the reference error. `responses` is empty, as they cannot be read, and the operation counts as not covered. |

An uncovered response belongs to an operation that only `#[SkipOpenApi]` tests
reached when its endpoint has `endpoint_state == "uncovered"` and
`attribute_skipped_requests > 0`. There is no response-row field for it: a
skip happens before status and content-type resolution, so which declared
response it would have hit is unknown.

### Response row

| Field | Type | Description |
|-------|------|-------------|
| `status_key` | `string` | Literal HTTP status (`"200"`) or spec range key (`"5XX"`, `"default"`). |
| `content_type_key` | `string` | The spec's original-cased media-type key (e.g. `"application/json"`), or the wildcard sentinel `"*"` for "any / no content-type". |
| `response_state` | `string` | One of `"validated"` (at least one observation passed), `"violated"` (none passed, at least one failed), `"skipped"`, `"uncovered"`. Namespaced as above. |
| `hits` | `integer` | Monotonic count of observations recorded for this pair across the run. |
| `skip_reason` | `string \| null` | Latest non-null skip reason, when `response_state` is `"skipped"`. |
| `unconstrained` | `boolean` | `true` when the row is `"validated"` and its declared body schema accepts every JSON value (see [Unconstrained responses](coverage.md#unconstrained-responses)). Always `false` for other states. |
| `directly_validated` | `boolean` | `true` when a validated observation selected this row's own status and content-type keys, compared case-sensitively — not only another row's that matches the same response (see [Direct validation](coverage.md#direct-validation)). Always `false` for other states. Absent from reports written before the field existed. |

### Attribute skip

| Field | Type | Description |
|-------|------|-------------|
| `reason` | `string \| null` | The attribute's `reason`, trimmed; `null` when it had none. |
| `requests` | `integer` | Calls skipped with that reason. |

Entries are sorted by `reason`, `null` first. The fields are always present,
also as `0` and `[]`.

### Unexpected observation

| Field | Type | Description |
|-------|------|-------------|
| `status_key` | `string` | The literal status observed. |
| `content_type_key` | `string` | The literal content-type observed. |

## SDK exercise

`specs.<name>.sdk_exercise` is independent from HTTP validation coverage:

| Field | Type | Description |
|-------|------|-------------|
| `response_total` | `integer` | Eligible JSON response schemas in the live spec. |
| `response_exercised` | `integer` | Eligible schemas whose SDK decoder callback was attempted at least once. |
| `response_unexercised` | `integer` | Eligible schemas with no decoder attempt. |
| `responses` | `array` | One row per eligible response schema, in stable spec order. |
| `unexpected_observations` | `array` | Recorded SDK attempts that no longer reconcile to an eligible response schema. |

Each `responses` row has:

| Field | Type | Description |
|-------|------|-------------|
| `endpoint` | `string` | `"{METHOD} {path}"` identity. |
| `method` | `string` | Declared operation method. Fixed HTTP methods are uppercase; custom OpenAPI 3.2 methods preserve their identity. |
| `path` | `string` | Spec path template. |
| `operation_id` | `string \| null` | OpenAPI `operationId`, when present. |
| `status_key` | `string` | Declared exact, range, or `default` response key. |
| `content_type_key` | `string` | Original-cased declared JSON-compatible media-type key. |
| `exercised` | `boolean` | Whether at least one decoder attempt was recorded. |
| `hits` | `integer` | Number of decoder attempts aggregated across the run/workers. |

Each SDK `unexpected_observations` row contains `endpoint`, `status_key`,
`content_type_key`, and `hits`.

## Schema branches

`specs.<name>.schema_branches` is present only when the run had
[`coverage.schema_branches`](coverage.md#schema-branches) on (for a merge:
when at least one worker sidecar carried schema-branch observations).

| Field | Type | Description |
|-------|------|-------------|
| `locations_observed` | `integer` | Schema locations at least one accepted response reached and whose every outcome is proven possible (see [schema branches](coverage.md#schema-branches)). |
| `locations_one_sided` | `integer` | Of those, the locations with at least one outcome no response showed. |
| `locations_unproven` | `integer` | Locations an accepted response reached whose other outcome no response showed and no changed copy of a response proved possible; not judged, and not in `locations_observed`. |
| `locations_incomplete` | `integer` | Locations not evaluated in full: a proof or probe budget ran out, a proof or probe threw, or a merged worker does not record the kind. Not counted in `locations_observed`, `locations_one_sided` or `locations_unproven`. Absent from reports before 3.0.0-beta.6. |
| `workers_missing` | `integer` | Worker sidecars of a merged run that carried no schema-branch observations; `0` for a sequential run. When it is not `0`, every "unseen" covers only the other workers. |
| `one_sided` | `array` | One row per one-sided location, sorted by endpoint, response, then pointer. Incomplete locations are never listed here. |
| `incomplete` | `array` | One row per incomplete location, in the same order, with `endpoint`, `status_key`, `content_type_key`, `schema_pointer`, `kind` and `seen` as below. Absent from reports before 3.0.0-beta.6. |

Each `one_sided` row has:

| Field | Type | Description |
|-------|------|-------------|
| `endpoint` | `string` | `"{METHOD} {path}"` identity. |
| `status_key` | `string` | Matched spec response key. |
| `content_type_key` | `string` | Matched spec media-type key. |
| `schema_pointer` | `string` | RFC 6901 pointer to the declaration, relative to the media-type schema. |
| `kind` | `string` | What the location decides: `nullable`, `array`, `property`, `enum`, `oneOf` or `anyOf`. New kinds may appear. |
| `seen` | `array<string>` | Outcomes at least one response showed. |
| `unseen` | `array<string>` | Outcomes no response showed, each proven possible. `nullable`: `null`, `non_null`; `array`: `empty`, `non_empty`; `property`: `present`, `absent`; `enum`: the JSON text of each declared value (`"draft"`, `1`, `null`); `oneOf` / `anyOf`: the index of each branch (`"0"`, `"1"`). |

## Spec digest

`specs.<name>.spec_digest` is present only when the run had
[`coverage.spec_digest`](configuration.md) on (for a merge: when at least one
worker sidecar carried spec digests). `gesso coverage:gate --require-spec-digest`
reads it; see
[Reports collected against another spec](coverage-gate.md#reports-collected-against-another-spec).

| Field | Type | Description |
|-------|------|-------------|
| `version` | `integer` | Digest algorithm version, currently `2`. Digests of different versions are not comparable, and the gate treats them as missing. |
| `digests` | `array<string>` | The distinct digests of the spec the run validated against, sorted. One for a sequential run or agreeing workers; more than one when merged workers ran against different specs; none when no worker recorded coverage on the spec. |
| `workers_missing` | `integer` | Worker sidecars of a merged run that recorded coverage on this spec but no digest (the setting was off, or the spec no longer loaded). |

```json
"spec_digest": { "version": 2, "digests": ["8650638376dc13d7ea6c6687cd2f6eb1"], "workers_missing": 0 }
```

## Strict findings

`specs.<name>.strict_required` is present only when the run evaluated
[`strict.required.run`](strict-required.md) (`warn` or `fail`), and
`specs.<name>.strict_additional_properties` only when it evaluated
[`strict.additional_properties.run`](strict-additional-properties.md) (not
`off`). A present key with `"findings": []` means the check ran and found
nothing; a missing key means it did not run. A partial run writes no JSON
report. The key is also left out when the check observed no response at
all, and, for a merge, when any worker sidecar carried no observations for
that check. Each block is `{ "findings": [...] }`, sorted by
`endpoint`, `status_key`, `content_type_key`, then the pointer. The findings
are the ones the run's GSO501 / GSO502 message lists.

Each `strict_required.findings` row has:

| Field | Type | Description |
|-------|------|-------------|
| `endpoint` | `string` | `"{METHOD} {path}"` identity. |
| `status_key` | `string` | Matched spec response key. |
| `content_type_key` | `string` | Matched spec media-type key. |
| `schema_pointer` | `string` | Body location of the object, in the [strict-required pointer notation](strict-required.md) (`/`, `/data`, `/items[*]`, `[*]`). |
| `missing_from_required` | `array<string>` | Keys present in every observed response at that location but not in `required`. |
| `hits` | `integer` | Responses that contributed to the comparison. |

Each `strict_additional_properties.findings` row has:

| Field | Type | Description |
|-------|------|-------------|
| `endpoint` | `string` | `"{METHOD} {path}"` identity. |
| `status_key` | `string` | Matched spec response key. |
| `content_type_key` | `string` | Matched spec media-type key. |
| `instance_pointer` | `string` | Body location of the undocumented property, in the same notation. |
| `property` | `string` | The undocumented property name. |
| `hits` | `integer` | Responses in which it was observed. |

## Test index

`specs.<name>.test_index` is present only when the run had
[`coverage.test_index`](coverage.md#test-index) on (for a merge: when at
least one worker sidecar carried a test index). It lists the test methods of
the last full run; see [Rerun the tests behind a change](recipes/focused-rerun.md).

| Field | Type | Description |
|-------|------|-------------|
| `truncated` | `boolean` | Whether any entry dropped tests past the cap of 20. |
| `workers_missing` | `integer` | Worker sidecars of a merged run that carried no test index; `0` for a sequential run. When it is not `0`, the entries cover only the other workers. |
| `observations_without_test` | `integer` | Validations that would have been indexed but ran outside a test method. |
| `entries` | `array` | One row per declared response at least one test validated, sorted by endpoint, then response. |

Each `entries` row has:

| Field | Type | Description |
|-------|------|-------------|
| `endpoint` | `string` | `"{METHOD} {path}"` identity. |
| `status_key` | `string` | Declared response key the response was validated against (`200`, `2XX`, `default`). |
| `content_type_key` | `string` | Declared media-type key, or `*` for a response without content. |
| `truncated` | `boolean` | Whether more than 20 test methods validated it; the first 20 in class and method order are listed. |
| `tests` | `array` | `{ "class": string, "method": string, "data_provider": boolean }`, sorted by class, then method. A test is listed once however many calls, data sets or repetitions validated the response. |

## Compatibility policy

- Additive changes (new fields, new enum values for `endpoint_state` / `response_state`, new schema-branch `kind` and outcome values) keep `schema_version` at `3`.
- Removals, renames, or shape changes bump `schema_version`.
- Schema version 3 adds the top-level aggregate and per-spec SDK exercise
  structures. All version 2 HTTP fields retain their names, types, and
  meanings. Version 2 had previously changed only the fixed `tool.name` from
  `studio-design/openapi-contract-testing` to `studio-design/gesso`.
- The `response_state` value `"violated"`, `response_violated` and
  `violated_response_count` were added within version 3; reports written before
  have none of them.
- `response_unconstrained`, `unconstrained_response_count`, and the response-row
  `unconstrained` flag are additive within version 3; they are always present.
- The response-row `directly_validated` flag is additive within version 3. The
  current producer always writes it; reports from earlier versions do not
  carry it, so the published schema does not list it in `required`.
- The endpoint `spec_error` is additive within version 3. It is written only for
  an operation that cannot be validated.
- The wire format used by paratest worker sidecars is **separate** from this schema. Coverage, strict, and SDK tracker state are versioned independently inside the sidecar envelope. Do not consume sidecar payloads as if they were the JSON report; they omit derived report fields and have a different compatibility policy.

## Generating the file

PHPUnit Extension (root `gesso.php`, with
`<bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>` in
`phpunit.xml`):

```php
return [
    'spec' => ['base_path' => 'openapi'],
    'coverage' => ['report_output' => ['json' => 'build/coverage.json']],
];
```

Paratest merge CLI:

```bash
vendor/bin/gesso coverage:merge \
  --spec-base-path=openapi \
  --report=json:build/coverage.json
```

Multiple format outputs are independent: setting the `markdown`, `junit`, `json`, and `html` entries of `coverage.report_output` simultaneously writes all four. A write failure on one does not block the others; severity follows the existing convention (subscriber WARN, CLI FATAL+exit 1).
