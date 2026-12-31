# Schema-driven fuzzing

The `ExploresOpenApiEndpoint` trait ships for Laravel only. It generates
deterministic request inputs for one operation or a filtered whole spec. Symfony,
Pest, and plain PHPUnit users call the framework-agnostic
[`OpenApiSpecExplorer::explore()`](#framework-agnostic-exploration) instead. The
workflow is inspired by
[Schemathesis][schemathesis], but the supported strategy matrix below is the
contract; this package does not claim feature parity.

```php
use Tests\TestCase;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Laravel\ExploresOpenApiEndpoint;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Attribute\OpenApiSpec;

#[OpenApiSpec('front')]
class CreatePetTest extends TestCase
{
    use ExploresOpenApiEndpoint;
    use ValidatesOpenApiSchema;

    public function test_create_pet_contract(): void
    {
        $this->exploreEndpoint('POST', '/v1/pets', cases: 50, seed: 1)
            ->each(function (ExploredCase $case): void {
                // Laravel parses form fields only from `parameters`, never from raw content.
                $form = $case->contentType === 'application/x-www-form-urlencoded';
                $this->call(
                    'POST',
                    $case->uri('/api'),
                    parameters: $form ? $case->bodyAsFormFields() : [],
                    cookies: $case->cookies,
                    server: $this->transformHeadersToServerVars([
                        'Accept' => 'application/json', 'Content-Type' => $case->contentType, ...$case->wireHeaders(),
                    ]),
                    content: $form ? null : $case->bodyAsString(),
                )->assertSuccessful();
            });
    }
}
```

What you get per case (`Studio\Gesso\Fuzz\ExploredCase`):

| Property | Description |
|--------|-------------|
| `body` | Generated body value (or `null` when the operation has no requestBody, or none the explorer can synthesize) |
| `contentType` | The media type `body` was generated for: `application/json` or a `+json` type, or `application/x-www-form-urlencoded` when that is the only schema-carrying media type. `multipart/form-data` is never synthesized; a required multipart-only body fails loudly |
| `query` | name → generated value for every `in: query` parameter; send it with `uri()` |
| `headers` | name → generated value for every `in: header` parameter (excludes the OpenAPI-reserved `Accept`/`Content-Type`/`Authorization`); send `wireHeaders()`, which writes each value in its declared style |
| `pathParams` | name → value for every `{placeholder}` segment |
| `cookies` | name → value to send for every `in: cookie` parameter, as a cookie bag holds it (decoded strings, an exploded object as one cookie per property). A dispatcher must forward these to its client's cookie bag — a `Cookie:` header alone never reaches `$request->cookie(...)` in Laravel or Symfony test clients. A PSR-7 client sends `cookieHeader()` as its `Cookie` header instead |
| `method`, `matchedPath` | The resolved spec template (`/v1/pets/{petId}`) and its method |
| `kind`, `targetKeyword`, `targetPointer` | Valid/invalid classification and the single constraint targeted by a negative case. `targetPointer` is the location followed by a JSON Pointer into the body or the parameter value, for example `body/grant_type` or `query` |
| `targetParameter` | Declared name of the parameter a negative case targets; `null` when it targets the body |
| `expectedStatusClasses` | Explicit response classes supplied for a negative case (for example `[4]`) |
| `seed`, `caseIndex` | Stable replay identity |

The collection is `Countable` and `IteratorAggregate`, so `foreach ($cases as $case)` works too if you prefer it over the fluent `each()` helper.

A Laravel route behind the `EncryptCookies` middleware (the `web` group)
decrypts every cookie and reads one that fails to decrypt as absent, so the
plain `cookies:` passed to `call()` arrive missing there. Send them with
`$this->withCookies($case->cookies)` and `get()` / `post()`, which encrypt
them, or list their names in the middleware's `$except`.

Use `$case->bodyAsString()` to serialize the body in `$case->contentType` for a
client that sends raw bytes; for JSON it is `$case->bodyAsJson()`, which encodes
the original value without loss. Laravel's `call()` and Symfony's
`KernelBrowser::request()` do not parse raw form content into the request's
input, so pass `$case->bodyAsFormFields()` as their `parameters` for a form case
instead, as above.
`bodyAsArray()` is a lossy compatibility helper for array-only consumers:
it recursively turns `{}` into `[]`, including nested objects. Feeding it to
Laravel's `postJson()` or Symfony's `jsonRequest()` can turn a generated valid
object case into an invalid array. Do not use `JSON_FORCE_OBJECT`, which would
also change genuine JSON arrays. `bodyAsJson()` encodes null as literal JSON
`null`; when an operation declares no body or a check omits a required body,
omit the raw content instead. Encoding failures throw `JsonException`.

Form-encoded bodies (`application/x-www-form-urlencoded`) go through
`bodyAsFormFields()`: values are sent as strings (`true` / `false`, numbers
verbatim), object-valued properties are JSON-encoded (the Encoding Object
default for an object), `null` properties are dropped, and lists use PHP bracket
notation (`tags[0]=a&tags[1]=b`), which is what `parse_str()` and HttpFoundation
read back. `encoding.<part>.style` / `explode` are not applied by the generator.
Every form case is checked the way the request validator will read it: a valid
case that no longer satisfies the schema once form-encoded (a required list that
must stay empty, a part `encoding` the generator does not apply) makes the
operation fail loudly, and a negative-case mutation is used only if the encoded
form still breaks its target. `42` for a string is the string `"42"`, a lone
value for a list is a one-item list, and an empty list drops out.

### How parameters are written

`uri($prefix)` writes the path and query parameters in their declared `style`
and `explode` ([OAS Style Examples][style-examples]), prepends an optional
application prefix, and appends the query string. `wireHeaders()` writes each
header in its `simple` style. The query string's spelling depends on the
case's `QuerySyntax`, chosen when the case is explored:

| Parameter | `QuerySyntax::OpenApi` | `QuerySyntax::Php` |
|---|---|---|
| path `simple` / `label` / `matrix`, header `simple` | Style Examples (`/pets/.1,2`, `X-Ids: 1,2`) | same |
| query `form` (`explode: false`), `spaceDelimited`, `pipeDelimited` | Style Examples (`ids=1,2`, `ids=1%7C2`) | same |
| query exploded `form` array | `ids=1&ids=2` | `ids[0]=1&ids[1]=2` (`ids[]=1&ids[]=2` when the name ends in `[]`) |
| query exploded `form` object | `R=100&G=200` | same; nested values in brackets |
| query `deepObject` | `color[R]=100` | same; nested values in brackets |
| cookie `form` / `cookie` | `cookies`: `['ids' => '1,2']` (`explode: false`), `['R' => '100', 'G' => '200']` (exploded object); `cookieHeader()` percent-encodes each value | same |
| a name no parameter declares | brackets via `http_build_query` | same |

| Entry point | Default |
|---|---|
| `OpenApiEndpointExplorer::explore()` / `exploreInvalid()` | `QuerySyntax::OpenApi` (`querySyntax:` argument) |
| `OpenApiSpecExplorer::explore()`, `OpenApiContractChecks::run()` | `QuerySyntax::OpenApi` (`->querySyntax()`) |
| `gesso fuzz:export` | `QuerySyntax::OpenApi` |
| Laravel `exploreEndpoint()` / `exploreInvalidEndpoint()` / `exploreSpec()` | `QuerySyntax::Php` (`querySyntax:` argument) |

PHP's query parser keeps only the last of repeated keys, so a PHP application
receives `ids=1&ids=2` as `"2"`. Dispatch into a PHP application (Laravel
`call()`, Symfony `Request::create()` or `KernelBrowser`, Pest) with
`QuerySyntax::Php`; send to anything else with `QuerySyntax::OpenApi`:

```php
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\QuerySyntax;

$cases = OpenApiEndpointExplorer::explore('front', 'GET', '/v1/pets', querySyntax: QuerySyntax::Php);
```

Each case is checked as its receiver reads it: the query with PHP's parser
(`Php`) or as repeated keys (`OpenApi`), headers trimmed as HTTP clients send
them, the path through the spec's path matcher, and cookies as the validator
reads a framework's cookie map. A valid case must read back
as the generated value and pass validation. For `QuerySyntax::Php`, that holds
for the query map PHP's parser builds and for Gesso's verdict on it; changes
made by middleware (Laravel's `TrimStrings`), header-name normalization, and how
a route splits a decoded path segment are the application's.

An operation is skipped (`exploreInvalid()` and `explore()` throw
`InvalidArgumentException`) when a generated value cannot arrive as generated,
for example:

- an element that holds its style's delimiter (`a|b` for `pipeDelimited`), a
  header with surrounding spaces or a line break, a path value that shifts a
  capture (`a.tar` in `/files/{name}.{ext}`), or, in `Php`, a path value with
  a `/`;
- a nested value outside `deepObject` / exploded `form` in `Php`, or any nested
  value in `OpenApi`, which OAS gives no spelling;
- a value the reader takes apart or renames: an exploded object with a property
  named like itself, two exploded objects that can hold each other's keys, and
  in `Php` a name with `.` or a space, a name ending in `[]`, a key with `]`, or
  more than 1,000 values;
- a `null` or empty child, a required parameter whose value sends nothing, and
  a scalar for `spaceDelimited` / `pipeDelimited` / `deepObject`;
- a `style` / `explode` with no defined serialization (`explode: true` with
  `spaceDelimited` / `pipeDelimited`, and before OpenAPI 3.2 `explode: false`
  with `deepObject` — in 3.2 `explode` has no effect on `deepObject`, so it is
  written as `color[R]=100` either way);
- an invalid declaration that request validation and `gesso doctor` also
  reject: a `style` the location does not allow (`style: matrix` on a header),
  or a non-string `style` / non-boolean `explode`;
- a required cookie a cookie map cannot carry: an exploded array of two or
  more items (one value per name), a name that is not an RFC 6265 token, or,
  in `style: cookie`, a value with characters outside the unreserved set,
  which is validated without percent-decoding. An optional one is left out of
  the case.

An optional query or header parameter whose generated value is `null`, `[]`, or
`{}` is left out of the case instead.

## Explore response payloads against a generated SDK

`OpenApiResponseExplorer` exercises the other side of the contract: whether a
generated SDK can decode every supported branch of one response schema and
encode the values without losing data. Unlike request exploration's fixed case
count and rotation, the response explorer derives enough cases to cover every
branch of every reachable choice point, then appends any requested
`extraCases`.

```php
use Studio\Gesso\Fuzz\GeneratedResponseCase;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;

OpenApiResponseExplorer::explore(
    'front',
    'POST',
    '/oauth/introspect',
    200,
    seed: 1,
)->each(function (GeneratedResponseCase $case): void {
    $model = ObjectSerializer::deserialize($case->bodyAsObject(), IntrospectResponse::class);
    $case->assertRoundTrip(ObjectSerializer::sanitizeForSerialization($model));
});
```

Laravel tests using `ExploresOpenApiEndpoint` can call
`$this->exploreResponseSchema(...)` with the same arguments except the spec
name. If `seed` is omitted, response exploration uses the replayable default
seed `0`. See the [SDK round-trip guide](sdk-roundtrip.md) for the complete case
contract, fidelity rules, deterministic replay, and unsupported response
outcomes.

To replace one-test-per-response maintenance with a loud spec-wide gate,
register explicit SDK mappings on `OpenApiResponseExplorer::exploreSpec()`:

```php
OpenApiResponseExplorer::exploreSpec('front', seed: 1)
    ->includeTags(['public'])
    ->mapResponse(
        'introspect',
        200,
        static fn (GeneratedResponseCase $case): mixed => sdk_decode($case->bodyAsObject()),
        static fn (mixed $model): mixed => sdk_encode($model),
    )
    ->failOnUnmapped()
    ->assertRoundTrips();
```

The plan uses the whole-spec tag/method/path/operation/deprecated filters and
stable per-operation crc32 seeds. Exact, range, and `default` status mappings
are supported; one mapping exercises every JSON media type for that response.
The summary distinguishes explicit skips from decoder and round-trip failures,
while `failOnUnmapped()` makes newly added unmapped schemas fail CI. Laravel
tests call `$this->exploreResponseSpec()` for the same builder. See the
[SDK round-trip guide](sdk-roundtrip.md#exercise-every-mapped-response-in-a-spec)
for callback and reporting details.

An SDK in another language can replay the same request and response cases from
the JSON that `gesso fuzz:export` writes; see
[Non-PHP clients](sdk-roundtrip.md#non-php-clients-export-the-cases).

## Explore a whole spec

`exploreSpec()` enumerates the Path Item operations defined by OpenAPI,
including 3.2 `additionalOperations`, then generates and dispatches cases for
every selected method supported by the explorer. It uses the same Laravel spec
resolution as response validation (`#[OpenApiSpec]`, `openApiSpec()`, then
`spec.default`). The two traits are designed to be composed:

```php
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\ExploredOperation;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Laravel\ExploresOpenApiEndpoint;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

class ApiContractTest extends TestCase
{
    use ExploresOpenApiEndpoint;
    use ValidatesOpenApiSchema;

    public function test_public_contract(): void
    {
        $summary = $this->exploreSpec(casesPerOperation: 20, seed: 20260711)
            ->includeTags(['public'])
            ->excludeOperations(['admin.users.destroy'])
            ->authenticateUsing(fn (ExploredOperation $operation) => $this->actingAs($this->userFor($operation)))
            ->dispatchUsing(function (ExploredCase $case) {
                $form = $case->contentType === 'application/x-www-form-urlencoded';

                return match ($case->method) {
                    HttpMethod::GET => $this->get($case->uri('/api'), $case->wireHeaders()),
                    HttpMethod::POST => $this->call(
                        'POST',
                        $case->uri('/api'),
                        parameters: $form ? $case->bodyAsFormFields() : [],
                        cookies: $case->cookies,
                        server: $this->transformHeadersToServerVars([
                            'Accept' => 'application/json', 'Content-Type' => $case->contentType, ...$case->wireHeaders(),
                        ]),
                        content: $form ? null : $case->bodyAsString(),
                    ),
                    default => throw new LogicException('Add the method to the test dispatcher.'),
                };
            })
            ->assertResponses(); // ValidatesOpenApiSchema auto_assert validates each response

        self::assertFalse($summary->hasSkips(), $summary->skips[0]->reason ?? '');
    }
}
```

### Framework-agnostic exploration

`ExploresOpenApiEndpoint` is Laravel-only; there is no Symfony equivalent.
Symfony, Pest, and plain PHPUnit users call `OpenApiSpecExplorer::explore()`
directly. It returns the same filter/hook builder, so everything below applies
unchanged:

```php
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;

$summary = OpenApiSpecExplorer::explore('petstore', casesPerOperation: 20, seed: 7)
    ->dispatchUsing(fn (ExploredCase $case) => $this->sendRequest($case))
    ->assertResponseUsing(fn (mixed $exchange) => $this->assertExchangeIsValid($exchange));
```

`dispatchUsing()` returns whatever your client produces and
`assertResponseUsing()` validates it. When the dispatcher hands
`$case->uri()` to a PHP application, add `->querySyntax(QuerySyntax::Php)`
([how parameters are written](#how-parameters-are-written)). The runnable
[`examples/psr7`](https://github.com/studio-design/gesso/tree/main/examples/psr7)
suite demonstrates this with `OpenApiPsr7Validator` assertions.

### Filters and hooks

- `includeTags()` / `excludeTags()` match when any operation tag overlaps.
- `includeMethods()` / `excludeMethods()`, `includePaths()` /
  `excludePaths()`, and `includeOperations()` / `excludeOperations()` use exact
  values. Fixed HTTP methods are canonicalized; OpenAPI 3.2 custom method
  spelling stays case-sensitive.
- Deprecated operations are excluded by default. Call `includeDeprecated()`
  to opt in.
- `setUpUsing()` and `tearDownUsing()` run once per operation;
  `authenticateUsing()` runs after setup and before its cases.
- `mutateCasesUsing()` runs per generated case and must return an
  `ExploredCase`. Its `withBody()`, `withQuery()`, `withHeaders()`,
  `withCookies()`, and `withPathParams()` helpers support credentials, stateful
  IDs, and other request-specific changes without mutating shared state.
  `withCookies()` replaces the map, generated cookies included: merge into it
  (`$case->withCookies([...$case->cookies, 'session' => $token])`).

Operations that are declared but cannot be generated are returned in
`SpecExplorationSummary::$skips` with their reason. This includes schema-less
required inputs and methods outside `GET`, `POST`, `PUT`, `PATCH`, `DELETE`, and
`QUERY`. Malformed `paths`, Path Item, `additionalOperations`, and Operation
Object nodes are spec errors, not unsupported operations: a structural preflight
fails before any request is dispatched. Filters intentionally remove operations
and therefore do not create skip entries. A filter set matching nothing fails
loudly instead of producing a test that asserted nothing.

### Replay and parallel runs

The global seed is deterministic. Each operation receives a stable derived
seed based on `(spec, method, path, global seed)`, so adding or reordering a
different operation does not change existing cases. A dispatch, mutation, or
assertion failure prints the spec, operation ID, method/path, both seeds, case
index, and a minimal `OpenApiEndpointExplorer::explore(...)` replay expression
(with `querySyntax: QuerySyntax::Php` for a `Php` case).
Each case also exposes `replayToken()`, `replaySnippet($specName)`, and
`curlSnippet($baseUrl)`. The token identifies generation inputs, the query
syntax included; the PHP and curl output include the concrete generated
request. `curlSnippet()` redacts sensitive header, query, path, form-field,
and JSON body values (`Authorization`, `Cookie`,
API-key/token/secret/password-style names) as `<redacted>`, inside object and
list values too (`filter=password,<redacted>`,
a JSON body's `{"profile":{"password":"<redacted>"}}`), so the command is safe to paste into CI
logs; the case's own body is not changed.
Cookies go out with `-b 'n=6; PHPSESSID=<redacted>'`: a cookie is shown only
while it has the value the explorer generated and its name is not sensitive, so
one a hook adds or changes (a session cookie) is redacted, and so are the
sensitive properties inside a non-exploded object (`creds=password%2C<redacted>`);
pass
`redactSensitiveHeaders: false` to keep the raw values.

The token and seeds are generator inputs; a test written by
[`writeRegressionTestsTo()`](#write-a-failing-case-out-as-a-regression-test)
holds the request itself and depends on neither.

Summaries are local immutable values; the explorer adds no process-global
aggregation. Run one plan per parallel worker partition and use the existing
coverage sidecar/merge workflow to aggregate validated response rows.

### Follow response links

Opt in with `followLinksUsing()` to chain operations connected by explicit
OpenAPI response [`links`](https://spec.openapis.org/oas/v3.2.0.html#link-object):

```php
use Psr\Http\Message\ResponseInterface;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;

$summary = OpenApiSpecExplorer::explore('front', casesPerOperation: 5, seed: 1)
    ->dispatchUsing(fn ($case, $operation) => dispatch_request($case))
    ->followLinksUsing(fn (ResponseInterface $response) => $response, maxDepth: 2)
    ->assertResponses();

// $summary->followedLinks counts the follow-up requests.
```

After every valid case, each link declared on the observed response status is
followed: Gesso generates one request for the target operation (seeded from the
root case and the link names, so chains replay deterministically), applies
`mutateCasesUsing()`, then overrides it with the link's `parameters` and
`requestBody` evaluated from the parent request and response
(`$response.body#/id`, `$request.path.petId`, …; `$request.header.*` is the
header as sent, `1,2` for an array). The follow-up is written in the plan's
query syntax and checked again once the link values are in: a value its
declared style cannot carry (`["a|b"]` for a `pipeDelimited` parameter) skips
the follow-up, with the reason in `SpecExplorationSummary::$skips`, and its
links are not followed. Otherwise the follow-up is dispatched
and asserted through the same hooks, inside the root operation's
`setUp`/`authenticate`/`tearDown` scope, and its own links are followed up to
`maxDepth` hops (a `(method, path)` already in the chain is dispatched but not
expanded again). Explicit exclusions (`excludeMethods()`, `excludePaths()`,
`excludeTags()`, `excludeOperations()`, and deprecated operations unless
`includeDeprecated()`) also apply to link targets; inclusion filters only
select the chain roots. Sibling links targeting `DELETE` run last, and a pair is
only checked when no other state-changing follow-up ran between the parent
response and the follow-up.

`followLinksUsing()` receives whatever `dispatchUsing()` returned and must
return a PSR-7 response or `['status' => int, 'headers' => array, 'body' => string]`.

Each (parent, follow-up) pair is checked:

| `LinkChainCheck` | Fails when |
|---|---|
| `use_after_free` | a 2xx `DELETE` is followed through a link by a 2xx `GET` of the same request path |
| `ensure_resource_availability` | a 2xx `POST`/`PUT`/`PATCH` is followed through a link by a `404`/`410` `GET` |

A `202 Accepted` parent is never checked: it only queues the work, so an
immediate read-back proves nothing.

A violation throws immediately with the ordered chain (`1. POST /pets → 201
(case 0, operation seed …)`, `2. [GetPet] GET /pets/1 → 404`), the replay call
for the root case, and a curl command for the last request. Chains are reported,
not reduced: `FailureReducer` keeps its single-case contract, and no
regression test is written for them.

Links are opt-in: plans without `followLinksUsing()`, specs without `links`, and
`negativeCases()` plans behave exactly as before. A link with both or neither of
`operationId`/`operationRef`, an external `operationRef`, an unknown target, a
target method the explorer cannot dispatch, an ambiguous or unknown bare
parameter name (qualify it as `path.id`, `query.id`, …) or an expression that
does not resolve fails loudly instead of being skipped.

### Safety for mutating operations

Whole-spec exploration can execute `POST`, `PUT`, `PATCH`, and `DELETE`. Run it
only against an isolated test database or disposable environment, wrap each
case/operation in your framework's transaction reset, and start with
`includeMethods(['GET', 'QUERY'])` when evaluating an unfamiliar spec. Use
`includeOperations()` for a deliberate allowlist when an endpoint triggers
external effects that a database rollback cannot undo.

## Generation behaviour

Every purportedly valid value is checked against the converted JSON Schema
before dispatch. A generator bug therefore fails locally with an `Internal
fuzz generator defect` diagnostic instead of sending invalid data to the API.

| Strategy | Valid generation | Targeted invalid mutation |
|---|---|---|
| Scalars | `type`, `const`, `enum`, nullable branches | wrong type (not for a string query, path, or header parameter: it travels as text, so a number is a valid string there), const/enum miss |
| Strings | min/max length, common regex patterns (including anchored character classes with fixed or `+` quantifiers, anchored sequences of fixed-width character classes and literal characters such as `^[0-9]{4}-[0-9]{2}$`, FQDN labels with a fixed domain suffix, and phone-number alternations), Unicode code points, Faker-backed email/UUID/date/time/URI/host/IP formats | below/above length, pattern miss, invalid recognized format |
| Numbers | inclusive/exclusive bounds and `multipleOf`, including OAS 3.0 boolean-exclusive lowering | outside/equal-exclusive bound, non-multiple |
| Arrays | `items`, `prefixItems`, min/max items, `uniqueItems` | too few/many or duplicate items; wrong type, except in a parameter where one scalar item is valid, since a lone value arrives there as a one-item list |
| Objects | properties, required, min/max properties, schema-valued/default additional properties | missing required, extra forbidden, too few/many properties, nested property constraint |
| Composition | Request cases rotate `oneOf`/`anyOf` and conditional branches. Response payload exploration guarantees at least one case for every branch of every reachable composition, nullable, and optional-property choice point. Both merge `allOf`/range assertions and preserve lowered discriminator branches. | deterministic composition miss where one can be isolated |

A sequence pattern is synthesized when it is anchored with `^` and `$` and
consists only of character classes (`[...]` without a `]` inside, or `\d`),
each with a fixed `{n}` quantifier or none, and literal characters: any
character other than `\ ^ $ . | ? * + ( ) [ ] { }`, or one of those escaped
with a backslash. It needs at least one class, at most 32 of them, and a total
length of at most 10,000 characters that `minLength` and `maxLength` allow.
`+`, `*`, `?`, `{n,m}`, groups, alternation, `\w` and `\s` inside a sequence
are outside the subset, and such a pattern still fails with the `supported
synthesis subset` diagnostic. A pattern beside a Faker-backed `format` is not
synthesized this way.

A recursive schema is written out once before generation. The first recursive
schema on the way down is complete, with its optional members and all
alternatives of each member. Where a member or an item leads back to a recursive
schema, only the required members of that one are generated. Every case is
checked against the recursive schema itself.

No case is generated for a recursive schema in three situations: no finite value
satisfies it, because a required member leads back to it at every depth; it is
too large once written out; or it is outside what the generators support, as any
other schema can be. A whole-document run lists the operation or response as a
skip and goes on. A single call throws with a message that starts with
`RecursiveSchema:`.

Arbitrary regex synthesis, `contains`,
`patternProperties`, `dependentSchemas`, and `unevaluated*` generation are not
currently strategies. Those keywords remain validator features; an operation
whose valid value cannot be synthesized fails locally with a supported-subset
diagnostic or is an explicit whole-spec skip carrying that reason.

Branch-complete response enumeration is bounded to 32 nested property/item
levels, 256 collected choice points, and 10,000 visited schema nodes across all
branch contexts. Exceeding any limit fails locally with a supported-subset
diagnostic; Gesso never returns partial branch coverage. A recursive schema has
no last level, so there the guarantee ends with the members of the first
recursive schema on the way down: what the objects in them hold varies from case
to case, without a case for each alternative.

- Request cases alternate optional object properties between included and omitted. Response payload exploration pins both presence branches for every reachable optional property.
- Required keys are always emitted.
- Path resolution accepts both the spec template form (`/v1/pets/{petId}`) and concrete URIs that match it (`/api/v1/pets/123` with `/api` in `spec.strip_prefixes`). Captured URI values are intentionally discarded — `pathParams` is always regenerated from the operation spec for consistency.

## Memory for large schemas

> **Experimental.** The effect, range, and default of `fuzz.cache_memory_mb` may change in a 3.x minor release;
> see [Experimental surfaces](versioning.md#experimental-surfaces).

The explorers check every value they generate against its schema, and keep
the schemas they have checked against parsed so the next check does not parse
them again. `fuzz.cache_memory_mb` in [`gesso.php`](configuration.md) is how
much memory those parsed schemas may hold, 16 MB by default:

```php
'fuzz' => [
    'cache_memory_mb' => 64,
],
```

Raise it when `exploreInvalid()` is slow on an operation with a large request
body. One call checks its cases against about a hundred variants of the body
schema, in the same order for every case, so it is fast when all of them fit
and gains little when only some do. In GitHub's REST API description 16 MB
holds them for 319 of 321 request bodies; the two largest, 38 KB of schema
each, need about 60 MB
([measurements](benchmarks/fuzz-value-checks.md#the-bound)).

- The budget is per process. Under a parallel runner every worker has its own.
- In a Laravel test the application's value is the one in force: the service
  provider applies `config('gesso.fuzz.cache_memory_mb')` on every boot, after
  the PHPUnit extension. A package tested with Testbench has no application
  `gesso.php`, so set that config value in the test's environment setup.
- It counts toward PHP's `memory_limit`, on top of what the run already uses.
- Schemas over the budget are dropped, least recently used first, and parsed
  again when they come back. The generated cases are the same at any value;
  `0` keeps only the schema checked last.

## `seed` and determinism

When [`fakerphp/faker`][faker] is installed, generation uses Faker's
locale-aware primitives and is deterministic for a given `seed:`. Date and
time formats are drawn up to 2020-01-01T00:00:00Z and written in UTC, so the
clock and the default time zone do not change them. Without it,
ordinary strings and scalar boundaries use deterministic counter-based values.
Supported character-class patterns sample multiple class members after the
first boundary case, so increasing `cases:` also increases their input variety.
Recognized formats such as email and UUID cannot be synthesized reliably by
that fallback: the existing one-shot warning is followed by the valid-case
self-check, so the operation fails locally rather than dispatching a value that
does not satisfy its format.

A Faker-backed format can sit beside a `pattern` or a length bound that the
drawn value misses, such as `format: uri` with `pattern: ^https://`. When
ordinary generation fails, Gesso switches an `http://` URI to `https://`, tries
the patterns it can synthesize, and draws a bounded number of further values.
If none satisfies the whole schema, the operation fails locally as before. A
seed that already generated a case keeps its value.

```bash
# Required when explored schemas use Faker-backed formats
composer require --dev fakerphp/faker
```

## Negative cases and reduction

Negative exploration requires the expected response class. There is no
implicit "anything except 5xx" fallback:

```php
$this->exploreInvalidEndpoint(
    'POST',
    '/v1/pets',
    expectedStatusClasses: [4],
    cases: 20,
    seed: 7,
)->each(function (ExploredCase $case): void {
    $form = $case->contentType === 'application/x-www-form-urlencoded';
    // The request is invalid on purpose; the trait still checks the response.
    $response = $this->withoutRequestValidation()->call(
        'POST',
        $case->uri('/api'),
        parameters: $form ? $case->bodyAsFormFields() : [],
        cookies: $case->cookies,
        server: $this->transformHeadersToServerVars([
            'Accept' => 'application/json', 'Content-Type' => $case->contentType, ...$case->wireHeaders(),
        ]),
        content: $form ? null : $case->bodyAsString(),
    );
    self::assertContains(intdiv($response->getStatusCode(), 100), $case->expectedStatusClasses);
});
```

For a whole spec, add `->negativeCases([4])` before `dispatchUsing()` and
inspect the same metadata in `assertResponseUsing()`. Each generated invalid
case is self-checked to ensure it actually fails the complete schema.
A parameter mutation is kept only if the request, written in the case's query
syntax and read back as its receiver reads it, still fails on the mutated
keyword at the mutated location of that parameter: an emptied object or list is
not sent, a lone value reads as a one-item list, and `;point=not-an-object` is
reported as a missing property, not a wrong type. A removal is kept only if the
parameter then arrives missing. A path parameter is never removed, because the
URI would keep the literal `{name}` segment, and a `Host` header is neither
removed nor changed, because the HTTP client supplies it. In `QuerySyntax::Php`
`User-Agent`, `Accept-Language`, and `Accept-Charset` are not removed either:
`Request::create()` fills them in.
An operation with no invalid target, such as one whose only parameter is an
unconstrained string query parameter, is reported as skipped by
`negativeCases()`; `exploreInvalid()` throws `InvalidArgumentException` for it.

`FailureReducer::reduce($case, $classify)` deterministically removes body
members only while the callback returns the original non-empty classification.
Use a stable value such as `status:500` or an exception class. Reduction is
deliberately classification-preserving; it never equates every failure.

### Write a failing case out as a regression test

Opt in with `writeRegressionTestsTo()` and a whole-spec plan writes each case
that fails dispatch or `assertResponseUsing()` to a test file you can commit:

```php
$this->exploreSpec(casesPerOperation: 20, seed: 7)
    ->writeRegressionTestsTo('tests/Feature/Regression', 'laravel', namespace: 'Tests\Feature\Regression', requestPrefix: '/api')
    ->dispatchUsing($dispatch)
    ->assertResponses();
```

The adapter is `laravel` (a PHPUnit class extending `$baseClass`, default
`Tests\TestCase`) or `pest` (an `it()` block; bind its directory with
`uses(TestCase::class, ValidatesOpenApiSchema::class)` in `tests/Pest.php`).
A relative directory is resolved against the working directory. The failure
message gains one line naming the file:

```text
Regression test: /app/tests/Feature/Regression/PostV1PetsRegressionA1b2c3dTest.php
```

```php
/**
 * Regression test for `POST /v1/pets`, written by Gesso from a failing explored case.
 * Recorded failure: status 500
 * Replay: OpenApiEndpointExplorer::explore('front', 'POST', '/v1/pets', cases: 4, seed: 123, querySyntax: QuerySyntax::Php)
 */
#[OpenApiSpec('front')]
final class PostV1PetsRegressionA1b2c3dTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_post_v1_pets_regression(): void
    {
        $response = $this->withoutValidation()->call(
            'POST',
            '/api/v1/pets',
            server: $this->transformHeadersToServerVars([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ]),
            content: '{"name":"a"}',
        );

        self::assertNotSame(500, $response->getStatusCode());
        $this->assertOpenApiResponse($response);
    }
}
```

The test holds the request itself, so it does not depend on the seed, the
generator, or the replay token, and it fails until the failure is fixed.
What it asserts depends on why the case failed:

| Failure | Assertion |
|---|---|
| An exception with failure codes (`[GSO212]`), such as `auto_assert` | the OpenAPI response assertion, which fails with the same codes |
| A status the case did not expect: anything but 2xx, or for a negative case a class outside `expectedStatusClasses` | `assertNotSame(<status>, …)` or `assertContains(intdiv(…, 100), [4])`, then the OpenAPI assertion |
| Another exception thrown while dispatching | the OpenAPI assertion; sending the request throws again |

A valid case's JSON body is first reduced with `FailureReducer`: the case is
dispatched again once per top-level body member, keeping a removal only when
the failure (exception class, failure codes, status) stays the same. Those
extra requests run inside the operation's hooks against the same
application, so read [Safety for mutating operations](#safety-for-mutating-operations).
Negative cases are written as generated.

The test is written incomplete (`markTestIncomplete()` or `->todo()`, with a
`// TODO`) and the line says `(incomplete: …)` when it cannot be trusted to
fail for the same reason:

- the plan registers `setUpUsing()` or `authenticateUsing()`, whose state the
  test does not recreate;
- a value `mutateCasesUsing()` added or changed under a sensitive name
  (`Authorization`, `api_key`, …, as in `curlSnippet()`) is written as
  `<redacted>`; values the explorer generated are kept;
- the failure has neither failure codes nor an unexpected status, for example
  a user assertion on a 2xx response or on a value without a status; such a
  case is not reduced either.

An existing file is never overwritten (`(already exists)`); the name carries a
digest of the operation, the case kind and target, and the failure, so the same
failure maps to the same file. When reduction or writing fails, the line reads
`Regression test: not written: <reason>` and the original failure is thrown
unchanged. Link chain failures, generation failures, and contract checks do
not write tests.

Schemathesis's [`--report-pytest-path`](https://schemathesis.readthedocs.io/en/stable/reference/cli/)
writes tests that assert the status codes the run observed, so they pass while
the bug exists. Gesso's tests assert the contract instead and fail until it
is fixed.

## Named contract checks

Schema validation cannot see protocol-level contract holes — an ignored
`security` requirement, a `required: true` header nobody checks, an
undocumented method that answers 200, invalid input that is accepted, valid
input that is rejected, another user's object that is served. The opt-in
`ignored_auth`, `missing_required_header`, `unsupported_method`,
`negative_data_rejection`, `positive_data_acceptance`, and
`object_level_authorization` checks probe those directly and live in `Studio\Gesso\Contract\`. See
[named contract checks](contract-checks.md).

## Remaining gaps

- Arbitrary ECMA-262 regex synthesis.
- `parameters[].content` fuzz generation.
- Cookies a name → value map cannot carry: an exploded array of two or more
  items, and `style: cookie` values with reserved characters (they would need
  the raw `Cookie` header sent beside the map).
- An optional parameter whose value cannot arrive skips the whole operation
  rather than leaving that parameter out.
- Structural shrinking inside nested arrays/objects; current reduction removes
  top-level body members.
- Regression tests for Symfony, PSR-7, and plain PHPUnit, for failures inside
  `exploreEndpoint()->each()`, and recreating the state hooks set up.
- Measurement-based feature parity with Schemathesis.
- Stateful chains beyond explicit `links`: parameter-name inference and
  `Location`-header learning (#400 phase 2).

[schemathesis]: https://github.com/schemathesis/schemathesis
[style-examples]: https://spec.openapis.org/oas/v3.2.0.html#style-examples
[faker]: https://github.com/FakerPHP/Faker
