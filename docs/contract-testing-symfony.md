# Contract testing a Symfony API with OpenAPI

Contract testing a Symfony API with OpenAPI takes four moving parts: the OpenAPI spec, a `WebTestCase` (or a plain `Request`/`Response` pair), one trait, and its assertions. This guide covers all four, then shows the full runnable example.

## What is OpenAPI contract testing?

**OpenAPI contract testing verifies that your live HTTP requests and responses conform to the OpenAPI schema you publish.** The spec is the source of truth; the tests confirm the implementation still matches it — nothing more, nothing less.

This is the *provider-side, spec-driven* flavour of contract testing. It is different from consumer-driven contract testing (Pact and friends), which starts from what each consumer expects. Both are valid. Provider-side spec testing shines when you already publish OpenAPI and want a fast, per-endpoint check that the implementation hasn't drifted.

## What you'll need

- PHP 8.3+ and Symfony 6.4, 7.x, or 8.x
- A Symfony application with `symfony/http-foundation`, `symfony/http-kernel`, and — for the `WebTestCase` / `KernelBrowser` flow — `symfony/framework-bundle` installed
- An OpenAPI 3.0, 3.1, or 3.2 document you want to enforce
- Gesso (`studio-design/gesso`), the framework-independent core plus its Symfony adapter

Install:

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit \
  symfony/http-foundation symfony/http-kernel symfony/framework-bundle
```

The Symfony packages are suggestions, not hard requirements of Gesso — the core stays framework-independent, so you pull them in yourself to use the Symfony adapter. Skip `symfony/framework-bundle` if you only want the plain `Request`/`Response` form (shown further down); include it for the `WebTestCase` flow.

## The four moving parts

### 1. The spec

Gesso finds spec files through the PHPUnit extension, not a Symfony bundle or a `config/packages/*.yaml` file. Put its settings in a root [`gesso.php`](configuration.md) and register the extension in `phpunit.xml`:

```php
// gesso.php
return [
    'spec' => ['base_path' => 'openapi', 'names' => ['petstore']],
];
```

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

`spec.base_path` is the directory holding your documents; `spec.names` lists the ones to report coverage for. YAML or JSON, 3.0.x, 3.1.x, or 3.2.x — the same loader accepts all of them (YAML needs `symfony/yaml`). Which spec a given test uses is pinned by a `#[OpenApiSpec]` attribute or by overriding `openApiSpec()`; without either, set `spec.default` in `gesso.php`.

### 2. A WebTestCase

Extend Symfony's `WebTestCase` (or a plain PHPUnit class if you're constructing requests by hand):

```php
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class PetsApiTest extends WebTestCase
{
    // ...
}
```

### 3. The trait

Mix in the Gesso Symfony assertion trait and name the spec:

```php
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Symfony\OpenApiAssertions;

#[OpenApiSpec('petstore')]
class PetsApiTest extends WebTestCase
{
    use OpenApiAssertions;
}
```

The trait adds three assertion methods: `assertOpenApiResponse($response, $request)` for responses, `assertOpenApiRequest($request)` for requests, and `assertOpenApiExchange($client)`, which runs both against the last call made by a test client.

### 4. The assertion

Either shape works. When you already have a `KernelBrowser` from `static::createClient()`:

```php
public function test_get_pets_matches_spec(): void
{
    $client = static::createClient();
    $client->request('GET', '/pets');

    $this->assertResponseIsSuccessful();
    $this->assertOpenApiExchange($client);
}
```

When you're constructing `Request` and `Response` objects directly — useful for unit-style tests that don't boot the kernel:

```php
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

$request = Request::create('/pets', 'GET');
$response = new Response(
    '[{"id":1,"name":"Fido"}]',
    200,
    ['Content-Type' => 'application/json'],
);

$this->assertOpenApiRequest($request, 200);
$this->assertOpenApiResponse($response, $request);
```

Both forms record spec coverage.

## Automatic validation

To validate every request a test makes without calling an assertion, register
the bundle for the test environment:

```php
// config/bundles.php
Studio\Gesso\Symfony\GessoBundle::class => ['test' => true],
```

Then use `ValidatesOpenApiExchanges` in place of `OpenApiAssertions` (it
includes it) in a `KernelTestCase` or `WebTestCase`:

```php
use Studio\Gesso\Symfony\ValidatesOpenApiExchanges;

#[OpenApiSpec('petstore')]
class PetsApiTest extends WebTestCase
{
    use ValidatesOpenApiExchanges;

    public function test_get_pets(): void
    {
        static::createClient()->request('GET', '/pets');

        $this->assertResponseIsSuccessful();
    }
}
```

A violation fails the test at the `request()` line, even with
`catchExceptions(true)`. The request is checked first, with the response
status, so a documented 422 still downgrades an invalid request as in
`assertOpenApiExchange()`. You can delete existing `assertOpenApiExchange()`
calls; explicit assertions keep running either way. A request to a path that the
document lacks fails with `GSO101`.

Three settings in `gesso.php` (read from `%kernel.project_dir%`) change what the
trait does. These are the defaults:

```php
'symfony' => [
    'auto_assert' => true,                   // validate each response
    'auto_validate_request' => true,         // validate each request
    'auto_inject_dummy_credentials' => true, // true, 'bearer', or false
],
```

A test that signs in with `loginUser()` authenticates through the session and sends
no `Authorization` header or API key, so an operation with a `security` requirement
would fail the request check (`GSO107`). `auto_inject_dummy_credentials` puts fixed
values for Bearer and API-key schemes into the validator's view of the request;
`'bearer'` covers Bearer only. The request itself does not change, and a credential
that the test sends is never replaced. An endpoint that forgot its access control is
therefore not reported here: the
[`ignored_auth`](contract-checks.md#ignored_auth) contract check finds it. The
explicit assertions do not fill anything in.

- `#[SkipOpenApi]` on the method or class turns it off for that test.
- `withoutValidation()`, `withoutRequestValidation()`, and
  `withoutResponseValidation()` skip the next request only.
- Sub-requests are not validated; with `followRedirects()`, each hop is.
- Streamed responses fail with the buffered-response message; skip them with
  `withoutResponseValidation()`.
- `insulate()` runs requests in another process and is not covered.
- Without the bundle in the test kernel, a test that boots it fails with
  "GessoBundle is not registered". With both switches off, Gesso prints a
  `[Gesso] NOTE:` once and validates nothing.
- The switches are compiled into the container. With `kernel.debug` off (as in
  most `test` environments), clear the test cache (`var/cache/test`) after
  changing them.

## The full example

The `examples/symfony` fixture in the Gesso repository installs and runs in CI on every push. To reproduce locally:

```bash
git clone https://github.com/studio-design/gesso.git
cd gesso/examples/symfony
composer install
composer test
```

The PHPUnit output ends with an `OpenAPI Contract Test Coverage` report: per spec, the share of endpoints fully covered and of `(method, path, status, content-type)` response rows validated, then a per-endpoint breakdown marking each row validated, violated, skipped, uncovered, or request-only. That report is the point of running the tests: passing tests prove *these* operations conform; the coverage report shows which ones you haven't covered yet.

## What to check next

Contract enforcement is the entry point. Three follow-ups matter for a real Symfony service:

- **Coverage in CI.** Set `coverage.min_coverage.endpoint` / `.response` in `gesso.php` so a PR that quietly stops testing an operation fails the build.
- **Preflight your spec.** Run `vendor/bin/gesso doctor --spec=openapi/petstore.json --strip-prefix=/api` in CI. It reports whether Gesso can load and enforce the document — version and dialect, references, warned-about keywords, structurally valid operations — and exits non-zero when it can't.
- **Schema-driven exploration.** Once the happy paths are green, generate request cases from the spec's schemas with `OpenApiSpecExplorer::explore()` and assert each dispatched response with the same validators the trait uses.

## FAQ

**Does this replace consumer-driven contract testing?**
No. Provider-side spec testing verifies that your implementation matches the spec you publish. Consumer-driven testing (Pact) verifies that specific consumers' expectations are still met. If you publish OpenAPI and every consumer generates from it, provider-side testing covers the contract. If you have consumers with expectations the spec doesn't capture, keep Pact for those.

**Does it work with a generated spec, like API Platform's?**
Yes. Gesso loads a spec file; it does not care how the file was produced. OpenAPI documents generated by other tools — including API Platform — are treated the same as hand-authored ones, so long as the output is a valid OpenAPI 3.0/3.1/3.2 document on disk.

**What about performance in a large test suite?**
The parsed spec is cached and reused across assertions in the same test run. Validation cost per assertion scales with response body size and schema depth, not the total number of tests.

**Does it validate requests too, or only responses?**
Both, but with separate calls. `assertOpenApiExchange($client)` validates the outbound request and then the response of the last client call. `assertOpenApiResponse($response, $request)` checks only the response — the `Request` is there to supply the method and path. Use `assertOpenApiRequest($request)` for the request side of hand-built pairs.

**Which OpenAPI versions are supported?**
3.0.x, 3.1.x, and 3.2.x. `oneOf`/`anyOf`/`allOf`/`not` are validated in every supported dialect, and `discriminator` mappings are enforced by default rather than treated as a hint. OpenAPI 3.1/3.2 keep native JSON Schema 2020-12 semantics — `const`, `prefixItems`, `unevaluatedProperties`/`unevaluatedItems`, `dependentSchemas`/`dependentRequired`, `$dynamicRef`/`$dynamicAnchor`. OpenAPI 3.0 runs through a Draft 07 compatibility pipeline, so those 2020-12-only keywords warn instead of being enforced there.

## Next step

The Symfony adapter is one of four; the same core powers Laravel, Pest, and PSR-7 setups. Start from the [Symfony quickstart](quickstarts/symfony.md), or jump to the [Schema-driven fuzzing guide](fuzzing.md) once your happy paths are green.

Source and issue tracker: [github.com/studio-design/gesso](https://github.com/studio-design/gesso). MIT licensed.
