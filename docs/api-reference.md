# API Reference

- [`OpenApiResponseValidator`](#openapiresponsevalidator)
- [`DecodedBody`](#decodedbody)
- [`OpenApiPsr7Validator`](#openapipsr7validator)
- [`OpenApiResponseExplorer`](#openapiresponseexplorer)
- [`OpenApiSpecExplorer`](#openapispecexplorer)
- [`OpenApiContractChecks`](#openapicontractchecks)
- [`OpenApiSpecLoader`](#openapispecloader)
- [`OpenApiCoverageTracker`](#openapicoveragetracker)

## `DecodedBody`

Both core validators take a `DecodedBody` as their body argument. Build it from
the wire JSON so `{}`, `[]`, literal `null`, and an absent body remain distinct:

```php
use Studio\Gesso\DecodedBody;

$body = $rawBody === ''
    ? DecodedBody::absent()
    : DecodedBody::fromJsonValue(json_decode($rawBody, false, flags: JSON_THROW_ON_ERROR));
```

`fromJsonValue()` wraps an already-decoded value; it does not parse JSON text.
Decode with `associative: false`, including nested objects. The validators then
know that an empty array is genuinely `[]`, so it fails `type: object`.
Framework and PSR-7 adapters do this for you; decoder provenance is internal.

`DecodedBody::present($value)` wraps a PHP array you already have. It keeps the
legacy behavior: a top-level empty array is interpreted as an empty object when
the schema explicitly accepts objects. `DecodedBody::present(null)` and
`DecodedBody::fromJsonValue(null)` mean present literal null.

Since 3.0 a bare value in place of a `DecodedBody` is a `TypeError`.
`DecodedBody::fromLegacy($value)` converts one the way v2 read it: `null` means
an absent body, an existing envelope is preserved, and anything else is
`DecodedBody::present($value)`.

## `OpenApiResponseValidator`

Main validator class. Validates a response body against the spec.

The optional `strictRequiredTracker` argument receives successful
response-body observations. Omitted, the validator uses the run's tracker (the
one the PHPUnit extension installs), read once when it is constructed. The
optional `maxErrors` parameter (default: `20`) limits how many validation errors
the underlying JSON Schema validator collects. Use `0` for unlimited, `1` to
stop at the first error.

The optional `responseContentType` parameter enables content negotiation: when provided, non-JSON content types (e.g., `text/html`) are checked for spec presence only, while JSON-compatible types proceed to full schema validation. When a non-JSON content type matches a spec media-type key that declares a `schema`, the body cannot be evaluated by the JSON Schema engine — the result is reported as `Skipped` (with a `skipReason`) rather than a clean success, so the unvalidated body is not miscounted.

```php
$validator = new OpenApiResponseValidator(maxErrors: 20);
$result = $validator->validate(
    specName: 'front',
    method: 'GET',
    requestPath: '/api/v1/pets/123',
    statusCode: 200,
    responseBody: DecodedBody::present(['id' => 123, 'name' => 'Fido']),
    responseContentType: 'application/json',
);

$result->outcome();      // OpenApiValidationOutcome (Success | Failure | Skipped)
$result->isValid();      // bool (true for both successes AND skipped results)
$result->isSkipped();    // bool (true when the status code matched validation.skip_response_codes)
$result->errors();       // string[]
$result->errorMessage(); // string (joined errors)
$result->issues();       // list<ValidationIssue> (structured view of errors())
$result->isTruncated();  // bool (true when maxErrors may have cut schema violations)
$result->matchedPath();  // ?string (e.g., '/v1/pets/{petId}', or a target's address)
$result->skipReason();   // ?string (non-null when skipped)
$result->specName();     // ?string (the spec name passed to the validator)
$result->matchedMethod(); // ?string (the method passed to the validator, not normalized)
```

The validators fill `specName()` and `matchedMethod()`. A result you build
yourself carries them only when you pass the factories' optional trailing
`specName:` / `matchedMethod:` arguments, and reports `null` otherwise.

The optional trailing `target` parameter (an [`OpenApiPathItem`](#openapipathitem))
validates against a webhook or callback Path Item instead of matching
`requestPath`. `OpenApiRequestValidator::validate()` takes it too.

`issues()` mirrors `errors()` one-to-one: each `ValidationIssue` carries the
same `message` plus a stable `category` slug (e.g. `request.security`,
`response.body` — the full list is in
[versioning.md](versioning.md#whats-covered-by-semver)) and the operation
context the validator resolved (`method`, `path`, `statusCode`,
`contentType`). A context field is `null` when that dimension does not apply
or was not resolved — request-side issues never carry a `statusCode`, and
`contentType` is set only on body issues (the resolved spec media-type key).
Assert on `category` and context instead of message wording —
the prose is not a compatibility surface. On schema violations,
`instancePath` carries the RFC 6901 JSON Pointer (`''` = document root —
the `message` prefix renders it as `[/]` for historical reasons) and
`keyword` the failing JSON Schema keyword (`type`, `required`, …): for
`request.body` / `response.body` issues the pointer is into the validated
body, for parameter / response-header issues into the named value.
`keyword` also carries synthetic violation kinds — `required` when a
required parameter, header, or security credential is missing, `format`
when a credential is present but not usable, and `parse` when an adapter
could not read or JSON-decode a body. Both stay `null` for
structural and spec-malformation errors, including non-schema body errors
such as a missing required body. `OpenApiValidationResult::failure()` needs
one issue per error, with the same message, and throws without them; use the
category `unknown` when none fits.
`code()` returns the issue's stable [failure code](failure-codes.md)
(`GSO212` for a `response.body` `type` violation), derived from `category`
and `keyword`; `vendor/bin/gesso explain <code>` explains it.
Schema violations also carry `schemaPointer`, an RFC 6901 pointer into the
schema the validator ran that ends at the failing keyword
(`/properties/name/type`). It may run through `/$defs/<name>`, whose names are
not part of the contract; `schemaOrigin` is the stable location. They also
carry `actual` / `expected`, short JSON excerpts of the failing value and of
that keyword's value. `schemaOrigin` (a `Studio\Gesso\SchemaOrigin` with
`file` and `pointer`) names where the failing schema node was declared before
`$ref` inlining (`front.json`, `/components/schemas/Pet`); it is `null`
when that cannot be established. `properties` (a
`Studio\Gesso\IssueProperties` with `kind`, `names` and `truncated`) names the
members a `required` list misses or `additionalProperties: false` rejects. See
[validation-json-schema.md](validation-json-schema.md#issue) for when each
is `null` and how `actual` is redacted.

To hand the full result to machine consumers (CI ingestion, IDE annotations),
render it as a versioned JSON document:

```php
use Studio\Gesso\JsonValidationResultRenderer;

$json = JsonValidationResultRenderer::render($result);
// Optionally embed a (pre-redacted) reproduction command:
$json = JsonValidationResultRenderer::render($result, $curlCommand);
```

The document shape (`schema_version` 1) is a compatibility surface — see
[validation-json-schema.md](validation-json-schema.md).

Framework adapters (Laravel, Symfony, Pest, PSR-7) can emit the same document
in their assertion failure messages instead of the plain text shape. Select
the mode process-wide with the `GESSO_VALIDATION_FORMAT` environment
variable (`text` | `json` | `agent` | `auto`), programmatically, or via `validation.format` in
`gesso.php` — the environment variable wins when set:

```php
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;

ValidationOutput::use(ValidationOutputFormat::Json); // e.g. in tests/bootstrap.php
ValidationOutput::reset();                           // restore the auto default
```

See [validation-json-schema.md](validation-json-schema.md#selecting-json-failure-output-in-adapters)
for the failure message shape and resolution rules.

Prefer `outcome()` when you need to distinguish all three states explicitly — PHPStan enforces `match` exhaustiveness, so adding a future outcome cannot silently slip past a caller:

```php
use PHPUnit\Framework\AssertionFailedError;
use Studio\Gesso\OpenApiValidationOutcome;

match ($result->outcome()) {
    OpenApiValidationOutcome::Success => null, // schema matched
    OpenApiValidationOutcome::Failure => throw new AssertionFailedError($result->errorMessage()),
    OpenApiValidationOutcome::Skipped => logger()->info('skipped', ['reason' => $result->skipReason()]),
};
```

## `OpenApiPsr7Validator`

Adapts PSR-7 messages to the request and response validators and records the
same coverage as framework integrations:

```php
use Studio\Gesso\Psr7\OpenApiPsr7Validator;

$validator = new OpenApiPsr7Validator('front');

$exchange = $validator->validateExchange($request, $response);
$requestResult = $exchange->requestResult();
$responseResult = $exchange->responseResult();
```

An omitted `maxErrors` constructor argument reads `validation.max_errors`
(else `20`), as on the core validators. Omitted skip-code arguments read
`validation.skip_response_codes` (else none) and
`validation.skip_request_validation_response_codes` (else `422` and `400`).
`gesso.php` reaches these arguments only when the PHPUnit extension is
registered.

Use `validateRequest()`, `validateResponse()`, or
`validateResponseForOperation()` when only one side is available. See the
[PSR-7 guide](psr7.md) for PHPUnit assertions, stream handling, and a PSR-15
test integration recipe.

## `OpenApiPathItem`

Names a webhook or callback Path Item, which no request path reaches. Pass it
as the trailing `target:` argument of `OpenApiRequestValidator::validate()`,
`OpenApiResponseValidator::validate()`, every `OpenApiPsr7Validator` method,
the PSR-7 and Symfony assertions, `OpenApiFakeResponse::for()`, and the
`OpenApiHttpFake::respond()` fakes, or to Laravel's `withOpenApiTarget()`.

| Member | Returns |
|---|---|
| `webhook(string $name)` | the Path Item at `webhooks[$name]` (OpenAPI 3.1+) |
| `callback(string $parentMethod, string $parentPathTemplate, string $callback, string $expression)` | the Path Item at `$expression` in callback `$callback` of the operation `$parentMethod $parentPathTemplate`; the expression is not evaluated |
| `address()` | `#` + the RFC 6901 pointer to the Path Item, e.g. `#/webhooks/newPet`; reported as the matched path |

See [Webhooks and callbacks](webhooks-and-callbacks.md).

## `OpenApiFakeResponse`

Builds one response for a consumer-side fake from a named spec: the declared
status, headers, and a body taken from the media type's `example` / first
`examples` entry, or generated from its JSON schema. Building a fake records no
coverage.

```php
use Studio\Gesso\OpenApiFakeResponse;

$fake = OpenApiFakeResponse::for('stripe', 'GET', '/v1/charges/{id}');
```

| Member | Returns |
|---|---|
| `for(string $specName, string $method, string $path, ?int $status = null, ?string $contentType = null, ?OpenApiPathItem $target = null)` | the fake; `$path` may be a template or a concrete path, `null` status selects the lowest declared `2xx`; a `$target` fakes that webhook or callback operation instead of matching `$path` |
| `status()` | `int` wire status |
| `headers()` | `array<string, string>`, including `Content-Type` when there is a body |
| `body()` | the decoded body, `null` for a response without content |
| `content()` | the wire body (`''` without content) |
| `contentType()` | the sent media type, or `null` |

`for()` throws `InvalidArgumentException` when the operation, status, or media
type is not declared, or when the response has neither an example nor a JSON
schema to generate from; it throws `RuntimeException` for a malformed spec node,
with the same message the response validator reports. The `Http::fake()` and
`MockHttpClient` responders built on it are described in
[Consumer-side contract testing](consumer-side-contract-testing.md).

## `OpenApiResponseExplorer`

Generates deterministic, branch-complete valid payloads for one response
schema and returns a non-empty `GeneratedResponseCases` collection:

```php
use Studio\Gesso\Fuzz\GeneratedResponseCase;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;

$cases = OpenApiResponseExplorer::explore(
    specName: 'front',
    method: 'POST',
    path: '/oauth/introspect',
    status: 200,
    contentType: 'application/json', // optional; first JSON type when null
    seed: 1,
    extraCases: 2,
);

$cases->each(function (GeneratedResponseCase $case): void {
    $decoded = sdk_decode($case->bodyAsObject());
    $case->assertRoundTrip(sdk_encode($decoded));
});
```

To exercise an SDK model by its exact, case-sensitive
`components.schemas` name without inventing an operation, use the same facade:

```php
$cases = OpenApiResponseExplorer::exploreComponent(
    specName: 'front',
    schemaName: 'IntrospectResponse',
    seed: 1,
    extraCases: 2,
);

$cases->each(function (GeneratedResponseCase $case): void {
    $decoded = sdk_decode($case->bodyAsObject());
    $case->assertRoundTrip(sdk_encode($decoded));
});
```

For explicit mappings across every selected operation response, build a
spec-wide plan:

```php
$summary = OpenApiResponseExplorer::exploreSpec('front', seed: 1)
    ->includeTags(['public'])
    ->mapResponse(
        'introspect',
        200,
        fn (GeneratedResponseCase $case) => sdk_decode($case->bodyAsObject()),
        fn (mixed $model) => sdk_encode($model),
    )
    ->failOnUnmapped()
    ->assertRoundTrips();
```

`OpenApiResponseSpecExploration` exposes the same tag, method, path,
operation-ID, and deprecated filters as `OpenApiSpecExploration`.
`mapResponse()` accepts an exact status, an OpenAPI range key, or `default`.
The returned `ResponseSpecExplorationSummary` contains execution counts,
executed `ExploredOperation` rows, categorized `decodeFailures` and
`roundTripFailures`, and `ResponseSpecExplorationSkip` rows. Callback failures
produce one aggregate assertion after all cases run; each
`ResponseSpecExplorationFailure` preserves the original throwable and replay
metadata. Mapping gaps are skips unless `failOnUnmapped()` is enabled.

Named components are converted with the spec's OpenAPI version and JSON Schema
dialect, response-side read/write semantics, and discriminator context. Their
cases have `null` `status` and `contentType` because no operation was selected;
`replaySnippet()` renders the corresponding `exploreComponent()` call.
Unknown, malformed, and otherwise unsupported schemas throw loudly
instead of returning an empty collection.

The collection is `Countable` and `IteratorAggregate`. Each readonly case
exposes `body`, nullable `status` and `contentType`, `seed`, `caseIndex`, and
`pinnedBranch`; `bodyAsObject()` supplies decoded JSON shapes to SDKs,
`bodyAsArray()` is a lossy compatibility view for array-typed consumers (empty
objects become arrays, including nested ones), and `replaySnippet()` renders a
focused reproduction. `assertRoundTrip()` first validates the SDK output
against the exact converted response schema, then requires all generated object
keys and values to survive recursively; JSON lists compare exactly.

The case count is derived from reachable schema choice points, not supplied by
the caller. An omitted `seed` uses `0`, and `extraCases` appends deterministic
rotation-only cases. One exception: when the default pass cannot generate the
schema (for example, a discriminated `oneOf`, whether or not its branches pin
the discriminator) and only a rerun that drops unreachable discriminator routes
can, adding `extraCases` can also change the earlier cases. No-content,
non-JSON-only, schema-less, and OpenAPI 3.2 `itemSchema` responses throw a loud
`InvalidArgumentException` carrying the structured resolver outcome. Laravel's
`ExploresOpenApiEndpoint::exploreResponseSchema()` resolves the configured spec
and delegates to the same facade; `exploreResponseSpec()` returns the spec-wide
plan. See the [SDK round-trip guide](sdk-roundtrip.md).

## `OpenApiSpecExplorer`

Builds a deterministic whole-spec exploration plan around the existing
single-operation generator:

```php
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;

$summary = OpenApiSpecExplorer::explore('front', casesPerOperation: 20, seed: 1)
    ->includeTags(['public'])
    ->excludeOperations(['admin.users.destroy'])
    ->dispatchUsing(fn ($case, $operation) => dispatch_request($case))
    ->assertResponseUsing(fn ($response) => assert_contract($response))
    ->assertResponses();
```

Filters are available for tags, methods, paths, operation IDs, and deprecated
operations. `authenticateUsing()`, `setUpUsing()`, `tearDownUsing()`, and
`mutateCasesUsing()` provide framework/auth/stateful-ID hooks. The returned
`SpecExplorationSummary` exposes executed operation/case counts, the executed
`ExploredOperation` rows (including their coverage keys), and a list of
`ExplorationSkip` entries. See [schema-driven request fuzzing](fuzzing.md).
`writeRegressionTestsTo($directory, 'laravel'|'pest')` writes each failing
case out as a test that fails until it is fixed
([details](fuzzing.md#write-a-failing-case-out-as-a-regression-test)).

Each `ExploredCase` exposes `bodyAsJson(): string` for raw HTTP content without
losing empty or nested objects, arrays, scalars, or numeric object keys. Encoding
errors throw `JsonException`; a null value encodes as `'null'`, so omit content
separately for no-body operations or missing-body probes. `bodyAsArray()` remains
a lossy compatibility view, not the recommended HTTP dispatch path.
`contentType` names the media type the body was generated for (`application/json`
unless the operation only offers a `+json` or `application/x-www-form-urlencoded`
schema); `bodyAsString()` serializes the body in that media type, and
`bodyAsFormFields()` returns the form field map behind it.

`uri()` writes path and query parameters in their declared `style` / `explode`
and `wireHeaders()` writes headers in their `simple` style. `cookies` holds the
cookies to send, name → value as a cookie bag holds them, and `cookieHeader()`
the `Cookie` header that carries them (`null` without cookies) for a client
that takes a header. The query spelling
follows the plan's `QuerySyntax`: `QuerySyntax::OpenApi` (the default, the OAS
Style Examples) or `QuerySyntax::Php` (what PHP's query parser reads, for a
dispatcher that sends `uri()` into a PHP application), set with
`->querySyntax()` on this plan and on `OpenApiContractChecks::run()`, or the
`querySyntax:` argument of `OpenApiEndpointExplorer::explore()` /
`exploreInvalid()`. See
[how parameters are written](fuzzing.md#how-parameters-are-written).

Call `followLinksUsing(fn ($dispatched) => $psr7Response, maxDepth: 2)` to
follow explicit response `links` from each valid case into seeded follow-up
requests, checked for the `LinkChainCheck` cases `use_after_free` and
`ensure_resource_availability`; `SpecExplorationSummary::$followedLinks`
counts them. See [Follow response links](fuzzing.md#follow-response-links).

Call `negativeCases([4])` to switch a whole-spec plan to targeted invalid
inputs and carry explicit expected response classes on each `ExploredCase`.
For one operation, use
`OpenApiEndpointExplorer::exploreInvalid(..., expectedStatusClasses: [4])` or
Laravel's `exploreInvalidEndpoint()`. `FailureReducer::reduce()` minimizes a
failing body while preserving a caller-defined failure classification.

## `OpenApiContractChecks`

Builds a plan of named negative contract checks — probes for protocol-level
holes schema validation cannot see:

| `ContractCheck` case | Probe | Default pass statuses |
|---|---|---|
| `IgnoredAuth` | the valid request without credentials, then with invalid ones | `401`, `403` |
| `MissingRequiredHeader` | the valid request with one `required: true` header omitted, gated behind a 2xx unmutated control request; state-changing methods are skipped unless the dispatcher is registered with `dispatchIsolatedUsing()` | any `4xx` |
| `UnsupportedMethod` | one deterministically chosen undocumented method per documented path | `405` |
| `NegativeDataRejection` | five requests that each break one schema keyword of the valid request, gated behind a 2xx control request; state-changing methods need `dispatchIsolatedUsing()` | any `4xx` |
| `PositiveDataAcceptance` | the valid request | any `2xx` or `3xx`, `401`, `403`, `404`, `409`, `429` |
| `ObjectLevelAuthorization` | the valid request for an object the first identity owns (`ownedObjectUsing()`), sent as a second identity (`authenticateSecondIdentityUsing()`), gated behind a 2xx control request as the first; secured operations with a path parameter only | `403`, `404` |

```php
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\OpenApiContractChecks;

$summary = OpenApiContractChecks::run('front', seed: 7)
    ->checks([ContractCheck::IgnoredAuth, ContractCheck::UnsupportedMethod])
    ->includeTags(['public'])
    ->expectedStatuses(ContractCheck::UnsupportedMethod, [405, 404]) // optional override
    ->expectedStatusClasses(ContractCheck::IgnoredAuth, [4])         // optional override
    ->dispatchUsing(fn ($case) => dispatch_request($case))
    ->report();

self::assertSame([], $summary->failures, $summary->describeFailures());
```

The plan shares the exploration filter set (tags, methods, paths, operation
IDs, deprecated) and the `authenticateUsing()` / `setUpUsing()` /
`tearDownUsing()` hooks — except that `IgnoredAuth` probes bypass
`authenticateUsing()` by design, and the `ObjectLevelAuthorization` probe runs
`authenticateSecondIdentityUsing()` in its place. Either `expectedStatuses()` or
`expectedStatusClasses()` replaces a check's whole default expectation.
`dispatchUsing()` may return an `int`, a PSR-7 response, or any object
exposing `getStatusCode(): int`; `dispatchIsolatedUsing()` is the same
registration plus the caller's promise that every dispatch is state-isolated,
which `MissingRequiredHeader` requires before probing a state-changing method. Probes never throw on a status mismatch — the
returned `ContractCheckSummary` collects every `ContractCheckFailure` (naming
the check, operation, dispatched mutation, and a replayable curl command) and
every explained `ContractCheckSkip`, plus `probedPaths` / `dispatchedProbes`
counts. See [named contract checks](contract-checks.md).

## `OpenApiSpecLoader`

Manages spec loading and configuration.

```php
OpenApiSpecLoader::configure('/path/to/bundled/specs', ['/api']);
$spec = OpenApiSpecLoader::load('front');
OpenApiSpecLoader::reset(); // For testing
```

`load()` returns the document with every `$ref` resolved, except recursive
ones; see [versioning](versioning.md#whats-covered-by-semver). It throws
`InvalidOpenApiSpecException` when one cannot be resolved, although the
validators still [validate the operations that do not reach it](supported-features.md).

## `OpenApiCoverageTracker`

Tracks which endpoints have been exercised, at `(method, path, statusCode, contentType)` granularity. `OpenApiRequestValidator` and `OpenApiResponseValidator` record automatically for every result whose path matched the spec, so every entry point — the framework traits, the PSR-7 adapter, and direct validator calls — feeds the tracker without an explicit call. Manual recording remains available for observations that never went through a validator, and every `recordRequestOn()` / `recordResponseOn()` call counts as its own observation: the arguments carry no exchange identity, so the tracker never guesses that a manual call refers to an exchange a validator already recorded. Suites still carrying the pre-2.6 quickstart's manual `recordResponse()` after `validate()` therefore report two hits for that exchange — delete the manual call; `validate()` already records. (`hits` is display-and-export only: covered/skipped states and coverage gates are unaffected either way.)

```php
use Studio\Gesso\Coverage\OpenApiCoverageTracker;

$tracker = OpenApiCoverageTracker::current();

// Request-side: an endpoint was reached without a response assertion
$tracker->recordRequestOn('front', 'GET', '/v1/pets');

// Response-side: full granularity (status + content-type spec keys)
$tracker->recordResponseOn(
    specName: 'front',
    method: 'GET',
    path: '/v1/pets',
    statusKey: '200',                  // spec key, or literal status when skipped
    contentTypeKey: 'application/json',// spec key (case preserved); null → "*"
    schemaValidated: true,             // false → state=skipped
    skipReason: null,
    violated: false,                   // true → state=violated (failed validation)
);

$coverage = $tracker->computeCoverageOn('front');
// [
//   'endpoints' => [...per-endpoint EndpointSummary, includes per-response sub-rows...],
//   'endpointTotal' => 45,
//   'endpointFullyCovered' => 12,
//   'endpointPartial' => 8,
//   'endpointUncovered' => 25,
//   'responseTotal' => 120,
//   'responseCovered' => 38,
//   'responseSkipped' => 4,
//   'responseUncovered' => 78,
//   ...
// ]
```

`OpenApiCoverageTracker::current()` returns the tracker the validators record
into in this process. The PHPUnit extension installs a fresh tracker at
bootstrap. Without the extension, the first call creates a tracker and later
calls reuse it.

```php
$hasCoverage = OpenApiCoverageTracker::current()->hasAnyCoverageOn('front');
```

This returns `true` if the tracker has recorded a request or response for
`front`. 3.0 removed the static `hasAnyCoverage()`, `recordRequest()`,
`recordResponse()`, `getCovered()` and `computeCoverage()`; see
[Static coverage tracker methods](migration/v3.md#static-coverage-tracker-methods).

`getCoveredOn()` is a diagnostic accessor returning `array<spec, array<"METHOD path", true>>`. See [CHANGELOG.md](https://github.com/studio-design/gesso/blob/main/CHANGELOG.md) for the migration from the pre-#111 endpoint-level shape.

## `ValidatesOpenApiSchema::jsonRaw()`

```php
public function jsonRaw(string $method, string $uri, string $json, array $headers = []): TestResponse
```

Laravel trait helper: Laravel's `json()` with a pre-encoded body. `$json` is
sent verbatim (use `'{}'` for an empty object, which a PHP array payload cannot
express). `Content-Type` / `Accept: application/json` and `CONTENT_LENGTH` are
defaulted; `$headers` overrides them. The response passes through the same
auto-assert / auto-validate-request path as `postJson()`. See
[setup](setup.md#raw-json-request-bodies-with-jsonraw).
