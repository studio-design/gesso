# Test stub scaffolding

`gesso stubs` writes test skeletons for the responses your suite does not
exercise yet. Point it at a spec and a [coverage document](coverage-json-schema.md)
and it generates one test class per operation, one test method per uncovered
`(status, content-type)` tuple — the same granularity the
[coverage report](coverage.md) measures.

```bash
vendor/bin/gesso stubs \
  --spec=openapi.json \
  --coverage=build/coverage.json \
  --adapter=laravel
```

```text
[Gesso] Wrote 3 files covering 7 uncovered responses to tests/Feature/Contract:
  + tests/Feature/Contract/DeletePetsPetIdTest.php
  + tests/Feature/Contract/PostPetsTest.php
  + tests/Feature/Contract/PutPetsPetIdTest.php

1 file already exists and was left untouched:
  = tests/Feature/Contract/GetPetsTest.php
```

Without `--coverage` the whole spec is scaffolded. With it, a response the
document reports as `validated` or `violated` gets no stub, because a test
already calls it; `uncovered` and `skipped` responses both get one, because a
skipped response is untested too.

Laravel users can run the same thing through Artisan, which takes the spec from
`spec.default` / `spec.base_path` in the root `gesso.php`:

```bash
php artisan gesso:stubs --coverage=build/coverage.json
```

## Options

| Option | Default | Meaning |
|---|---|---|
| `--spec=<path>` | required | OpenAPI document (`.json` / `.yaml` / `.yml`). |
| `--coverage=<path>` | — | Coverage JSON (`schema_version` 3). Omit to scaffold the whole spec. |
| `--spec-name=<name>` | `--spec` filename | Key under `specs` in the coverage document, and the spec name written into the generated tests. |
| `--adapter=<name>` | `phpunit` | `phpunit`, `laravel`, `symfony`, or `pest`. |
| `--output-dir=<dir>` | per adapter | Where to write. `tests/Contract`, or `tests/Feature/Contract` for `laravel` and `pest`. |
| `--namespace=<ns>` | per adapter | Namespace for the generated classes. Ignored by `pest`. |
| `--base-class=<fqcn>` | per adapter | Test class to extend — `PHPUnit\Framework\TestCase`, or `Tests\TestCase` for `laravel`. Ignored by `pest`. |
| `--dry-run` | off | Report what would be written without writing it. |
| `--format=<name>` | `text` | `text` or `json`: how the run summary is rendered. |
| `--output-file=<path>` | stdout | Write the run summary there. This is the summary of what was written, not the stubs. |
| `--request-prefix=<path>` | none | Prepend the application's mount path to generated Laravel, Symfony, or Pest requests, e.g. `/api`. Does not configure runtime path matching. |

`--format=json` prints `schema_version` (currently `2`), `tool`, `dry_run`,
`output_dir`, `written`, `skipped`, and `not_stubbed` (each entry has a
`reason` of `unreachable`, `malformed`, or `unsupported`, plus a `detail`). The
stubs themselves are always separate files under `--output-dir`. See the
[CLI reference](cli.md#stubs-json) for an example, and
[`schemas/stubs.v2.schema.json`](schemas/stubs.v2.schema.json) for the JSON Schema.

Exit code `0` means stubs were written or there was nothing left to stub; `2`
means a usage error or an unreadable input. Shared conventions:
[CLI reference](cli.md#exit-codes).

The Artisan command takes the same options except `--spec-name`, `--format`, and
`--output-file`: its summary goes to the Artisan console. Its `--spec` accepts a spec *name*
resolved under `spec.base_path` as well as a path, and its `--adapter` defaults to `laravel`.

## Applications mounted under a prefix

If your spec declares `/users` but Laravel serves `/api/users`, generate the
request with an explicit mount path:

```bash
vendor/bin/gesso stubs --spec=openapi/api.json \
  --coverage=build/coverage.json --adapter=laravel --request-prefix=/api

# Equivalent, using Laravel's configured spec:
php artisan gesso:stubs --coverage=build/coverage.json --request-prefix=/api
```

The generated test calls `/api/users`; its class name, spec attribute, and
coverage identity still refer to the original operation. Path parameter values
and query strings are retained. For example, `/users/7?q=alice` becomes
`/api/users/7?q=alice`. The runtime validator matches that request to `/users`
when the spec's `servers` declare `/api`; otherwise set `spec.strip_prefixes`
to `['/api']` in `gesso.php`. See [server base paths](setup.md#server-base-paths).

The prefix is an absolute URI path, not a URL: `/api` and `/api/v1` are accepted;
hosts, query strings, fragments, and unencoded whitespace are rejected. Encode
spaces and non-ASCII characters with percent encoding. Trailing slashes are
removed before prepending, so `/api/` behaves like `/api`; an empty prefix or `/`
leaves requests unchanged. The spec's root path `/` becomes `/api/`.

Omitting the option preserves existing output. The generator does not infer a
mount from `servers` or `strip_prefixes`, and does not remove an existing prefix
from a spec path. Only supply the portion missing from the spec's paths. The
response-only `phpunit` adapter rejects a non-empty normalized prefix because
it does not send HTTP requests.

Existing files are still never overwritten, including when you change the
prefix. Edit an existing test's URL yourself or use a fresh output directory to
preview a new stub. New tests still start incomplete: review their payload,
authentication, and fixtures before removing the marker. The
[Scramble example](recipes/scramble.md#generate-the-missing-422-test) verifies this
workflow through to a passing coverage gate.

## What ends up in a stub

Each generated test is marked incomplete — `markTestIncomplete()`, or `->todo()`
for Pest — so a freshly scaffolded suite reports outstanding work instead of
failures. Removing that line is how you say the stub is finished.

Everything the spec pins down is filled in:

- **Path and query.** Path template variables are substituted, and required
  query parameters are appended. Values come from the parameter's `example`
  (or an `examples` entry), then its schema's `example` (and, from OpenAPI
  3.1, `examples`), then `schema.default` / `schema.enum`, then a type- and
  format-shaped placeholder (`1` for an integer, a zero UUID for
  `format: uuid`, …). `TODO` is the last resort.
- **Required headers.** `in: header` parameters marked `required` are passed on
  the request.
- **Bodies.** A request body or response `example` (or the first entry of
  `examples`) becomes the literal in the stub, preserving `{}` versus `[]`
  even when nested. A request body whose media type declares none falls back
  to its schema's `example`, then (from OpenAPI 3.1) the first entry of the
  schema's `examples` array. `externalValue` examples are never fetched.
  `gesso doctor` checks each of these examples against its schema
  ([GSO314](failure-codes.md#gso314)). Without one you get a type-shaped
  placeholder (`{}` for objects, `[]` for arrays, a scalar for a declared
  scalar type) under a
  `// TODO` comment. This is not schema-driven generation: required properties
  and other constraints still need filling in. The call shape follows the media
  type: array-compatible JSON uses JSON helpers; empty objects and scalars use
  raw JSON. `application/x-www-form-urlencoded` and
  `multipart/form-data` are sent as request fields so the form decoders see a
  field map, and anything else goes out as a raw body. Whichever shape it
  takes, the declared media type is set explicitly — `Request::create()` would
  otherwise default a form request to `application/x-www-form-urlencoded` (and
  leave `PATCH` with no `Content-Type` at all), so a multipart operation would
  never match its own `requestBody`. A multipart stub points at `UploadedFile`
  for the file parts rather than hand-building a boundary.

  "JSON" here means what the validator means by it — `application/json` or a
  `+json` suffix. `application/vnd.acme+json` uses the same JSON dispatch rules;
  `application/notjson` does not. A spec key that is a *range* (`application/*`,
  `*/*`) is not something a client can put on the wire, so the stub sends a
  concrete type the range covers.

  A form body on an `additionalOperations` method goes out as raw urlencoded
  bytes rather than request fields: `Request::create()` only moves its
  parameters into the request bag for POST/PUT/PATCH/DELETE/QUERY, and routes
  anything else into the query bag. `multipart/form-data` has no raw-byte form
  the decoder can parse back. A multipart body on a custom method is therefore
  only a dead end when it is `required` *and* no other media type is declared:
  an optional body is simply omitted, and an operation that also offers
  urlencoded is stubbed through that. A body no Content-Type resolves back to
  at all — a `text/*` key, which no JSON type selects and no form type covers —
  is the other dead end. Either way the operation is reported as not stubbable
  for the Laravel, Pest, and Symfony adapters rather than emitted as a request
  that would silently validate as skipped. The `phpunit` adapter is unaffected
  by both — it only validates responses and never builds a request, so no
  `requestBody` can cost it an operation.

  A request media type is resolved the way `RequestBodyValidator` does, which
  is not how responses resolve. Its JSON route has no exact-match preference,
  so only the first JSON key (or `application/*`) is ever selected by a JSON
  Content-Type. And forms are the one non-JSON family it still checks against a
  schema, which makes `multipart/form-data` the way to reach a `multipart/*`
  range — unreachable through every other route. Where several media types are
  declared, the one whose schema is actually enforced wins: an operation
  offering both `application/xml` and `multipart/form-data` is stubbed through
  the form, because the XML would validate as Skipped whatever the body is.
- **Status codes.** A range key such as `4XX`, or `default`, is exercised as a
  concrete code with a comment saying which one was picked. The code is chosen
  the way the runtime resolver reads the spec — exact keys win over ranges, and
  ranges over `default` — so an operation declaring both `400` and `4XX` gets a
  `4XX` stub sending 401, not one that would silently validate the `400` schema.
  A key no status can reach (a `4XX` alongside all 100 exact 4xx codes) is
  reported rather than stubbed, because no test could ever cover it. A key that
  is not a status, a range, or `default` is reported as malformed and does not
  affect its operation's valid keys — run [`gesso doctor`](doctor.md) for those.
- **Specification extensions.** An `x-` key on a Responses Object is not a
  response and gets no stub.
- **Content negotiation.** Each response media type gets its own `Accept`
  header, so two media types declared under one status do not both resolve to
  the same response. A range key (`application/*`) is exercised as a concrete
  type it covers — sending the range itself would make the validator read the
  body as non-JSON and skip the schema, so a violating body would pass. The
  declared key still names the test and the coverage tuple it closes. Which
  substitute works depends on the key: the JSON resolver takes an exact match
  first and otherwise the first JSON entry, so a range declared *alongside* a
  literal JSON key is unreachable through a JSON Content-Type. A non-JSON one
  reaches it — the general matcher matches `<type>/*` in its second pass — but
  only pays off when the range declares no `schema`, since a non-JSON type that
  lands on one is skipped as a contract this engine cannot evaluate. So a
  schema-less range is stubbed with a concrete non-JSON type, and a range
  carrying a schema next to a JSON sibling is reported rather than stubbed.
  The substitute is searched for rather than guessed, on both halves of the
  media type: a spec is free to declare the invented type the stub would have
  reached for, and `*/*` is only matched after every `<type>/*` sibling, so a
  document ranging over `application/*` and `text/*` gets something like
  `image/…` for its full wildcard.
- **Bodies only a skip can reach.** OpenAPI 3.2 `itemSchema` items are checked
  only from a raw stream body, which the stub's placeholder is not, and a non-JSON media type carrying a
  `schema` is a contract this JSON Schema engine does not evaluate. Both still
  get a stub — it exercises the endpoint and moves the tuple off `uncovered` —
  but with a `TODO` saying the assertion can only ever pass as Skipped, because
  the generated `isValid()` is satisfied by a skip and the coverage document
  will keep reporting the tuple as skipped rather than validated. This applies
  to the request body as well as the response, except for the `phpunit` adapter,
  which never sends a body.
- **Responses without `content`.** These become a single "no content" test, the
  same tuple the coverage tracker records for a 204.

```php
#[OpenApiSpec('petstore')]
final class PostPetsTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_post_pets_201_application_json(): void
    {
        $this->markTestIncomplete('Exercise POST /pets returns 201 application/json.');

        // TODO: adjust the payload your application expects.
        $payload = [
            'name' => 'Fido',
        ];

        $response = $this->postJson(
            '/pets',
            $payload,
            [
                'Accept' => 'application/json',
            ],
        );

        $response->assertStatus(201);
        $this->assertOpenApiResponse($response);
    }
}
```

With `--adapter=laravel`, the trait and its import are left out when the base
class, one of its parents, or a trait they use already has
`ValidatesOpenApiSchema`. Declared in both classes, the trait would validate
every response twice, and `withoutValidation()` would skip only the first pass.
A base class Composer cannot load is treated as having no trait.

Stubs generated before 3.0.0-beta.5 always declare the trait. If your base test
case uses it, delete `use ValidatesOpenApiSchema;` and its import from those
files; `gesso stubs` never rewrites them.

Each adapter follows its own [quickstart](quickstarts/laravel.md) idiom, so
generated code reads like the documented usage rather than a dialect of its own.
A request body that Laravel's JSON helpers cannot carry — an empty object, a scalar, or a
non-JSON media type — is sent through `call()` with an explicit `Content-Type`
instead of `postJson()`.

Pest stubs default into `tests/Feature/Contract` because they generate Laravel
HTTP calls: they need the
`uses(TestCase::class, ValidatesOpenApiSchema::class)->in('Feature')` binding
from [the Pest guide](pest-plugin.md) to have a harness once `->todo()` comes
off. Point `--output-dir` elsewhere only if your `uses(...)` reaches there.

## Re-running it

The command never overwrites a file. Once you have edited
`PostPetsTest.php`, a later run reports it as untouched and writes only the
operations that have appeared since. Output is deterministic — operations are
ordered by `METHOD path`, responses by status then content type — so two runs on
the same inputs produce byte-identical files.

That makes the loop straightforward: run your suite, regenerate, fill in the
next batch.

```bash
vendor/bin/phpunit                      # writes build/coverage.json
vendor/bin/gesso stubs --spec=openapi.json --coverage=build/coverage.json
```

Class names come from the method and path — `GET /pets/{petId}` becomes
`GetPetsPetIdTest` — not from `operationId`, so a document that reuses an
`operationId` cannot collide two operations into one file. Where two paths do
normalise to the same name (`/foo-bar` and `/foo/bar`), each gets a suffix
derived from its own endpoint, so neither is dropped and neither name shifts
when an unrelated operation joins the spec. Collisions are resolved against
every operation the spec declares, not just the uncovered ones, so a name stays
put once the other side of a collision goes green.

`--spec` is loaded through the runtime loader, which resolves a *name* and
searches `.json` before `.yaml` before `.yml`. Passing `--spec=openapi.yaml`
next to an `openapi.json` fails rather than silently stubbing the JSON —
the same shadowing check [`gesso doctor`](doctor.md) makes.

## Two specs with the same path

Class and file names come from the method and path, not from the spec. When two
specs both declare `GET /pets`, both get a `GetPetsTest`. Give each spec its own
directory **and** its own namespace:

```bash
vendor/bin/gesso stubs --spec=openapi/front.json \
  --output-dir=tests/Contract/Front --namespace='Tests\Contract\Front'
vendor/bin/gesso stubs --spec=openapi/admin.json \
  --output-dir=tests/Contract/Admin --namespace='Tests\Contract\Admin'
```

In Laravel:

```bash
php artisan gesso:stubs --spec=front \
  --output-dir=tests/Feature/Contract/Front --namespace='Tests\Feature\Contract\Front'
php artisan gesso:stubs --spec=admin \
  --output-dir=tests/Feature/Contract/Admin --namespace='Tests\Feature\Contract\Admin'
```

With one directory for both, the second run finds `GetPetsTest.php` and leaves it
untouched, so the second spec gets no test. With two directories but one
namespace, PHPUnit stops at the second file with `Cannot redeclare class`.

Two other options look related but change no class name: `--spec-name` picks the
spec in the coverage document and in the generated test, and `--request-prefix`
changes the URL that the test calls. With `--adapter=pest` the directories are
enough, because a Pest file declares no class and ignores `--namespace`.

## Scope

Only the methods the coverage tracker records are stubbed: `GET`, `POST`, `PUT`,
`PATCH`, `DELETE`, `QUERY`, and OpenAPI 3.2 `additionalOperations`. `OPTIONS`,
`HEAD`, and `TRACE` never appear in a coverage document, so a stub for one could
never turn a tuple green. Stubs are planned from `paths` only: webhook and
callback operations are coverage rows, but they get no stub, because a stub
calls a URL and a target has none.

Generated tests are yours to edit; they are ordinary test files with no runtime
dependency on the generator.
