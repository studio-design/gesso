# SDK response round-trip testing

Server response validation proves that the provider emits spec-valid data. It
does not prove that a generated client SDK can deserialize every shape allowed
by the same response schema. `OpenApiResponseExplorer` closes that boundary by
generating valid response payloads, handing them to your SDK, and verifying the
SDK's re-encoded output.

## Plain PHPUnit

Configure specs in the normal test bootstrap, then select one response by its
method, path, wire status, and optional content type:

```php
use Studio\Gesso\Fuzz\GeneratedResponseCase;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;
use Studio\Gesso\Spec\OpenApiSpecLoader;

OpenApiSpecLoader::configure(__DIR__ . '/specs');

OpenApiResponseExplorer::explore(
    'front',
    'POST',
    '/oauth/introspect',
    200,
    contentType: 'application/json',
    seed: 1,
)->each(function (GeneratedResponseCase $case): void {
    // The generated SDK must accept every spec-valid payload.
    $model = ObjectSerializer::deserialize(
        $case->bodyAsObject(),
        IntrospectResponse::class,
    );

    // The SDK must also preserve every generated value when it re-encodes.
    $case->assertRoundTrip(
        ObjectSerializer::sanitizeForSerialization($model),
    );
});
```

Omit `contentType` to select the first JSON-compatible media type exactly as
response validation does. Status resolution also shares validator behavior:
an exact response key wins, followed by an `X00` range key and `default`.

## Named component models

Some generated SDK models map directly to `components.schemas` entries and are
not reachable through one useful operation/status pair. Select those models by
their exact, case-sensitive component name:

```php
OpenApiResponseExplorer::exploreComponent(
    specName: 'front',
    schemaName: 'IntrospectResponse',
    seed: 1,
)->each(function (GeneratedResponseCase $case): void {
    $model = ObjectSerializer::deserialize(
        $case->bodyAsObject(),
        IntrospectResponse::class,
    );

    $case->assertRoundTrip(
        ObjectSerializer::sanitizeForSerialization($model),
    );
});
```

Component schemas use the spec's OpenAPI version, JSON Schema dialect,
response-side read/write semantics, and discriminator context. The returned
cases have `null` `status` and `contentType`, while `replaySnippet()` records an
`exploreComponent()` call. Unknown, malformed, and otherwise
unsupported component schemas throw instead of producing an empty green run.

## Exercise every mapped response in a spec

Use `exploreSpec()` when one test should discover the selected operations and
exercise every mapped JSON response schema:

```php
$summary = OpenApiResponseExplorer::exploreSpec('front', seed: 1)
    ->includeTags(['public'])
    ->mapResponse(
        operationId: 'introspect',
        status: 200,
        decode: static fn (GeneratedResponseCase $case): mixed =>
            ObjectSerializer::deserialize(
                $case->bodyAsObject(),
                IntrospectResponse::class,
            ),
        encode: static fn (mixed $model): mixed =>
            ObjectSerializer::sanitizeForSerialization($model),
    )
    ->failOnUnmapped()
    ->assertRoundTrips();
```

Mappings are explicit `(operationId, declared response status)` pairs. The
status accepts an integer/exact string such as `200`, a range key such as
`2XX`/`2xx`, or `default`. One mapping applies to every JSON media type under
that response; Gesso never guesses model names. The decode callback receives
the `GeneratedResponseCase` and `ExploredOperation`. The encode callback
receives the decoded value followed by the same case and operation, so either
callback can use response and replay metadata.

The plan supports the same include/exclude filters for tags, methods, paths,
operation IDs, and deprecated operations as whole-spec request exploration.
Deprecated operations are excluded by default. Operations without an
`operationId` remain discoverable, but their schemas are mapping gaps because
there is no stable mapping key to guess.

Every operation receives a crc32-derived seed based on the spec name, method,
path, and global seed. Mapping registration and spec traversal order therefore
do not change an existing operation's generated cases. `extraCases` appends
the requested deterministic cases to every explored schema (with one exception
for schemas that only a rerun can generate; see
[the API reference](api-reference.md)).

When all mapped callbacks succeed, `assertRoundTrips()` returns a
`ResponseSpecExplorationSummary` with executed operation, response-schema, and
case counts plus structured skips. Unmapped JSON schemas are always skips with
`mappingGap: true`; `failOnUnmapped()` promotes all such gaps to one assertion
failure after discovery. No-content, non-JSON-only, missing-schema, and
`itemSchema` responses are explicit non-mapping skips with structured reasons.
Malformed spec nodes fail immediately with the shared response resolver's
location-aware diagnostic.

Decoder exceptions and encode/round-trip failures are collected across all
remaining cases, then reported under separate `Decode failures` and
`Round-trip failures` headings. Each row includes the operation, declared and
representative wire statuses, content type, seed, case, pinned branch, and
`OpenApiResponseExplorer::explore()` replay expression.

## SDK exercise coverage

Gesso records an SDK exercise attempt immediately before it invokes a decoder
callback. Both supported callback paths contribute:

- `GeneratedResponseCases::each()` for one operation response;
- the decode callbacks executed by `exploreSpec(...)->assertRoundTrips()`.

Generating a collection or iterating it manually with `foreach` does not prove
that a decoder ran and records nothing. Use `each()` when you want direct
exploration to contribute to SDK exercise coverage. Named
`exploreComponent()` cases also remain outside this metric because a component
does not identify a response `(method, path, status, content-type)`.

The denominator is derived independently from the live spec. It contains every
resolved JSON-compatible response media type with a schema. A range counts only
when the response declares no JSON media type: `application/*`, or else `*/*`,
which is generated and replayed as `application/json`. A `*/*` with
`format: binary` is a download and does not count. The denominator excludes
no-content responses, non-JSON media types, missing or non-JSON schemas, and
OpenAPI 3.2 `itemSchema` streams. An attempt counts even if the decoder then
throws: coverage answers whether the boundary was exercised, while the thrown
exception or round-trip mismatch remains a normal test failure.

The console, Markdown, HTML, JUnit, and JSON coverage reports show exercised
and unexercised SDK response schemas. The console, Markdown, HTML, and JUnit
reports include the SDK section only when the run recorded at least one SDK
exercise observation, an `sdk_exercise` threshold is configured, or the run
recorded no HTTP coverage (the SDK section is then the whole report), so a suite
that never uses the harness does not see a permanent 0%. The JSON report always
carries the SDK figures. See the
[coverage threshold gate](coverage.md#coverage-threshold-gate) to enforce a
minimum percentage.

## Laravel

The `ExploresOpenApiEndpoint` trait uses the same spec-name precedence as the
validation traits: method/class `#[OpenApiSpec]`, `openApiSpec()`, then
`spec.default`.

```php
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Fuzz\GeneratedResponseCase;
use Studio\Gesso\Laravel\ExploresOpenApiEndpoint;

#[OpenApiSpec('front')]
final class IntrospectSdkTest extends TestCase
{
    use ExploresOpenApiEndpoint;

    public function test_sdk_accepts_every_introspection_shape(): void
    {
        $this->exploreResponseSchema(
            'POST',
            '/oauth/introspect',
            200,
            seed: 1,
        )->each(function (GeneratedResponseCase $case): void {
            $model = ObjectSerializer::deserialize(
                $case->bodyAsObject(),
                IntrospectResponse::class,
            );
            $case->assertRoundTrip(ObjectSerializer::sanitizeForSerialization($model));
        });
    }
}
```

For a spec-wide plan, replace the single-response call with
`$this->exploreResponseSpec(seed: 1)`. It returns the same
`OpenApiResponseSpecExploration` builder shown above while resolving the spec
name from the method/class attribute, `openApiSpec()`, or `spec.default`.

Schema-to-model mapping deliberately stays in your test. Gesso does not guess
class names or conventions from openapi-generator, Kiota, or another SDK tool.

## Branch-complete cases

For a fixed converted schema and seed, the explorer produces at least one case
for every branch of every reachable supported choice point:

- `oneOf` and `anyOf` branches;
- `if`/`then`/`else` and conditional `allOf` branches;
- nullable branches;
- presence and omission of optional object properties, including choice points
  nested beneath those properties.

A recursive schema has no last level: see
[where the guarantee ends](fuzzing.md#generation-behaviour).

The number of cases is therefore derived from the schema. `extraCases` defaults
to `0` and appends deterministic rotation-only cases when you want more values;
it does not replace any branch-pinned case. The existing supported-subset and
enumeration bounds remain loud. Every generated value is self-validated before
your callback runs. Omitting `seed` uses the replayable default seed `0`; the
effective seed is stored on every case and included in `replaySnippet()`.

## Case values and fidelity

`GeneratedResponseCase` is readonly and exposes:

| Member | Meaning |
|---|---|
| `body` | Raw generated PHP value |
| `bodyAsObject()` | JSON round-trip with objects decoded as `stdClass`; arrays and scalars retain their JSON shape |
| `bodyAsArray()` | Lossy associative compatibility view: empty objects become arrays, even when nested; scalar bodies throw. Prefer `bodyAsObject()` for SDK input |
| `status`, `contentType` | Selected wire status and declared media-type key; both are `null` for named components |
| `seed`, `caseIndex` | Deterministic replay identity |
| `pinnedBranch` | Target JSON Pointer plus zero-based branch, for example `/properties/aud/oneOf@0`; `null` for an extra case |
| `replaySnippet()` | Minimal `explore(...)` or `exploreComponent(...)` reproduction |

`assertRoundTrip()` makes two assertions in order:

1. The re-encoded value must satisfy the same converted JSON Schema used to
   generate the case, including the selected OpenAPI dialect and discriminator
   enforcement.
2. Every generated object key/value must survive recursively. SDK-specific
   extra object keys are allowed, while generated JSON lists and scalar values
   compare exactly, including scalar types.

Assertion failures include the seed, case index, pinned branch descriptor, and
replay snippet. Exceptions thrown directly by the SDK decoder remain visible to
PHPUnit unchanged.

## Non-PHP clients: export the cases

> **Experimental.** `gesso fuzz:export` may change or be removed in a 3.x minor release;
> see [Experimental surfaces](versioning.md#experimental-surfaces).

The harness above runs inside PHPUnit. An SDK written in another language
gets the same cases from `gesso fuzz:export`, which writes them to one JSON
document:

```bash
vendor/bin/gesso fuzz:export --spec=openapi.json --seed=1 --output-file=cases.json
```

| Option | Default | Meaning |
|---|---|---|
| `--spec=<path>` | required | OpenAPI document (`.json`, `.yaml`, `.yml`). |
| `--seed=<int>` | `1` | Global seed, the same as `exploreSpec(seed:)`. |
| `--side=<side>` | `both` | `responses`, `requests`, or `both`. |
| `--cases=<n>` | `30` | Request cases per operation, for valid and for invalid cases each. Response cases are branch-complete, as in [Branch-complete cases](#branch-complete-cases). |
| `--format=json` | `json` | The only format. |
| `--output-file=<path>` | stdout | Where the document goes. |
| `--operation-id=<id>` | every operation | Export only the operation with this `operationId`. Repeat the flag for more than one. |

The command exits `0` when it wrote the document, `1` when case generation
failed or nothing could be generated, and `2` for invalid usage, an unreadable
spec, or an unwritable output file. Skipped operations are listed in the
document and counted on stderr.

When generation fails, stdout stays empty and stderr names the side, the
operation, its seeds, a replay expression, and the constraint that stopped it;
a response failure also names the status and the media type:

```text
[Gesso] Whole-spec response generation failed.
Side: responses
Spec: openapi
Operation: listRecords
Method/path: GET /records
Status: 200
Content type: application/json
Global seed: 1
Operation seed: 1571229766
Replay: OpenApiResponseExplorer::explore('openapi', 'GET', '/records', 200, 'application/json', seed: 1571229766)
Cause: keyword 'pattern' at schema pointer '/properties/value/pattern': String pattern '^(?=a)b$' is outside the fuzz generator's supported synthesis subset.
```

A request failure adds `Case:` when it belongs to one case. The schema pointer
is read from the root of the request body, parameter, or response schema that
Gesso validates against: `$ref`s are inlined, and an OpenAPI 3.0 schema is
converted, so a `nullable` one can gain a `oneOf`. It is left out when Gesso cannot tell which keyword
failed. The text never holds a generated value or a whole schema, and its
wording is not part of the compatibility promise.

### Rerun one operation

After fixing one endpoint, export only its cases:

```bash
vendor/bin/gesso fuzz:export --spec=openapi.json --seed=1 --operation-id=createToken --output-file=cases.json
```

`--operation-id=<id>` exports only that operation. Repeat it for more than one.
The value is matched whole and case-sensitively, and is never split on commas,
because an operationId may contain one. An empty value, or an ID no exported
operation has, is a usage error (exit `2`) and nothing is written. An operation
without an `operationId` cannot be selected, a deprecated operation is not
exported, and an ID that several operations declare selects all of them, with
a note on stderr.

The rows are exactly the ones the full export holds for that operation, with
the same seeds and case indices, because each operation's seed derives from
the global seed, its method and its path, not from what else is selected.

Selection happens before generation. On a 1,200-operation spec with
`--side=requests`, the full export wrote 47 MB with a 93 MiB peak resident
set; `--operation-id` for one operation wrote 38 KB with 49 MiB, most of which
is PHP itself, in under 2% of the time.

Memory does not grow with the number of operations; one operation's `--cases`
are held at a time. The document is collected in
PHP's temporary directory (`sys_temp_dir`) once it passes 2 MiB and is written
out only when complete, so a run whose case generation fails writes nothing. If
that directory has no room or cannot be written, the command exits `2`.

Your SDK's test runner then reads the file. A Node test with the built-in
runner, where `decodeResponse` and `encodeResponse` stand for your SDK's
wire-to-model layer, and `captureRequest` calls your SDK with the case's values
and returns the URI, headers (lower-case names) and body it sent to a stub:

```js
// sdk-roundtrip.test.mjs — run with `node --test`
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { captureRequest, decodeResponse, encodeResponse } from './sdk.mjs';

const { requests, responses } = JSON.parse(readFileSync('cases.json', 'utf8'));

for (const c of responses) {
  test(`${c.method} ${c.path} ${c.declared_status} case ${c.case}`, () => {
    const model = decodeResponse(c.operation_id, c.status, c.body);
    // A snake_case <-> camelCase conversion that also renames dictionary
    // keys fails here.
    assert.deepStrictEqual(encodeResponse(c.operation_id, c.status, model), c.body);
  });
}

for (const c of requests.filter((c) => c.kind === 'valid')) {
  test(`${c.method} ${c.uri} request case ${c.case}`, async () => {
    const sent = await captureRequest(c);
    assert.equal(sent.uri, c.uri);
    for (const [name, value] of Object.entries(c.wire_headers)) {
      assert.equal(sent.headers[name.toLowerCase()], value);
    }
    if (c.content_type !== null) assert.deepStrictEqual(sent.body, c.body);
  });
}

// `target` says which input is missing, so a failure names it.
for (const c of requests.filter((c) => c.target?.keyword === 'required')) {
  const { location, parameter, pointer } = c.target;
  test(`${c.method} ${c.path} case ${c.case} needs ${location} ${parameter ?? ''}${pointer}`, async () => {
    await assert.rejects(captureRequest(c));
  });
}
```

`deepStrictEqual` is stricter than the PHP check, which allows extra object
keys. `JSON.parse` also rounds integers above 2^53; read the file with a
parser that keeps them if your schemas allow such values. On the request
side, compare what your SDK serializes for each `valid` case with that
case's `body`, `uri`, and `wire_headers`. `query`, `path_params`, and
`headers` are the generated values, not their wire form. The last loop is for
an SDK that refuses a call without a required input; drop it if yours does not.

### Document format

An excerpt, exported from Gesso's own `tests/fixtures/specs/fuzz-export.json`
(the JSON Schema is [`schemas/fuzz-export.v1.schema.json`](schemas/fuzz-export.v1.schema.json)):

```json
{
    "schema_version": 1,
    "tool": { "name": "studio-design/gesso", "version": "3.1.0" },
    "spec": "fuzz-export",
    "seed": 1,
    "cases_per_operation": 30,
    "faker": true,
    "responses": [
        {
            "method": "GET", "path": "/prices", "operation_id": "listPrices",
            "status": 200, "declared_status": "200", "content_type": "application/json",
            "seed": 1666033708, "case": 0, "pinned_branch": null,
            "body": { "meta": {}, "labels": { "property0": "value" } }
        }
    ],
    "requests": [
        {
            "kind": "valid", "target": null,
            "method": "POST", "path": "/tokens", "operation_id": "createToken",
            "uri": "/tokens", "path_params": {}, "query": {}, "headers": {}, "wire_headers": {}, "cookies": {},
            "content_type": "application/x-www-form-urlencoded",
            "body": "grant_type=client_credentials&scopes%5B0%5D=read&scopes%5B1%5D=write",
            "seed": 1550864268, "case": 0
        },
        {
            "kind": "invalid",
            "target": { "location": "body", "parameter": null, "pointer": "/grant_type", "keyword": "required" },
            "method": "POST", "path": "/tokens", "operation_id": "createToken",
            "uri": "/tokens", "path_params": {}, "query": {}, "headers": {}, "wire_headers": {}, "cookies": {},
            "content_type": "application/x-www-form-urlencoded",
            "body": "scopes%5B0%5D=write&scopes%5B1%5D=read",
            "seed": 1550864268, "case": 1
        }
    ],
    "skips": [
        {
            "scope": "response", "method": "GET", "path": "/prices", "operation_id": "listPrices",
            "status": "204", "content_type": null,
            "reason": "NoContent: the response declares no content block"
        }
    ]
}
```

- `spec` is the file name without its extension. It is the spec name a PHP
  test would use, and it feeds every per-operation `seed`.
- `responses[].status` is the status sent on the wire. `declared_status` is
  the key in the spec (`200`, `2XX`, `default`). For `default`, the wire
  status is the representative Gesso picks, which can be outside 200–599;
  filter on it if your HTTP stub rejects such statuses. `content_type` is the
  declared media type and can be a range, `application/*` or `*/*`.
- `seed` and `case` are the per-operation seed and the case index. With
  them, PHP regenerates the case: `OpenApiResponseExplorer::explore()` for a
  response, `OpenApiEndpointExplorer::explore()` for a `valid` request, and
  `OpenApiEndpointExplorer::exploreInvalid()` with expected status classes
  `[4]` for an `invalid` one.
- `requests[].uri` is the request target in the OAS
  [Style Examples](https://spec.openapis.org/oas/v3.2.0.html#style-examples)
  spelling of every declared parameter (`ids=1&ids=2` for an exploded array),
  for any HTTP client. A PHP application reads repeated keys as the last one:
  to replay a case into one, regenerate it from `seed` and `case` with
  `querySyntax: QuerySyntax::Php` instead of sending `uri`. An operation whose
  values cannot be written in their declared style is listed in `skips`.
- `requests[].wire_headers` maps each header parameter to the string to send,
  in its declared `simple` style: `{"k": "abc"}` is `k,abc`, or `k=abc` with
  `explode: true`. An optional header with an empty value is in neither map,
  because it would not be sent. Compare only these names: the map
  leaves out `Content-Type`, cookies, credentials, and headers your HTTP client
  adds. OpenAPI does not fix how a number or boolean is written; Gesso writes
  `1` for `1.0` and `true` or `false`.
- `requests[].kind` is `valid` or `invalid`, the generator's classification.
  An invalid case breaks one constraint. No case removes a path parameter,
  because `uri` would keep its `{placeholder}`.
- `requests[].target` is what an `invalid` case breaks, and `null` for a
  `valid` one:
  - `location` is `body`, `query`, `header`, `path`, or `cookie`, and
    `parameter` is the parameter's name as declared in the spec, `null` only
    for the body. A `cookie` object sent as one cookie per property still has
    its declared name here.
  - `pointer` is an [RFC 6901](https://www.rfc-editor.org/rfc/rfc6901) JSON
    Pointer to the value that was changed, removed, or added, inside the body
    or the parameter value. `""` is the whole value, and a property `a/b` is
    `/a~1b`. For a form body it points into the fields before encoding. A
    broken array is targeted as a whole, never by item, so a segment such as
    `007` is a property name.
  - `keyword` is the JSON Schema keyword that no longer holds. With
    `required`, `pointer` names what is missing: `""` is the whole body or
    parameter. A removed body has a `null` `content_type`; a body changed to
    JSON `null` keeps its content type.
- `requests[].content_type` is `null` when the request carries no body: the
  operation declares none, or the case removed a required body. Otherwise
  send `body` with that content type. A JSON body is the JSON value, so a
  `null` body with a content type is a JSON `null`, and an empty object stays
  `{}`. A form body is the encoded string Gesso sends.
- `skips[].scope` is `response`, `request.valid`, or `request.invalid`.
  `reason` is diagnostic prose, not a contract.
- Deprecated operations are left out, as in the PHP explorers, and are not
  listed as skips.

Responses come first, then valid requests, then invalid requests. Each group
follows the spec's path order and, within a path, Gesso's fixed method order
(the OpenAPI fixed fields, then `additionalOperations`). The same spec files, file name,
options, Gesso version, and Faker installation give byte-identical output.
New fields keep `schema_version: 1`; removals, renames, and type changes
increase it.

## Loud unsupported responses

Exploration never returns an empty collection. Resolution failures and response
shapes that cannot represent one buffered JSON document throw
`InvalidArgumentException` with a structured outcome name. These include:

- responses without a `content` block, including 204-style responses;
- responses declaring only non-JSON media types;
- selected media types without `schema`;
- selected non-JSON schemas; and
- OpenAPI 3.2 streaming responses using `itemSchema`.

Use `explore()` for one resolved operation response, `exploreComponent()` for
one named model schema, or `exploreSpec()` for explicit mappings across a spec.
