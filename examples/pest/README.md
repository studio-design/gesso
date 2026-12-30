# Pest plugin example

Runnable Laravel + Pest sample for `studio-design/gesso`.
Mirrors the patterns documented in the
[Pest plugin guide](../../docs/pest-plugin.md).

## Run it

```bash
cd examples/pest
composer install
vendor/bin/pest
```

All tests pass, and the report ends with `endpoints: 2/3 fully covered`: nothing
validates a documented response of `GET /v1/health`. The suite covers response
schema validation, request schema validation, the `skipResponseCodes:` per-call
argument, and expectation chaining.

## What's in here

| Path | Purpose |
|---|---|
| `composer.json` | Wires the library via a `path` repository (`../..`). In your real project, replace it with `composer require --dev "studio-design/gesso:^3.0@beta" pestphp/pest --with-all-dependencies`. |
| `openapi/petstore.json` | Tiny OpenAPI 3.1 spec with three endpoints (`GET /v1/pets`, `POST /v1/pets`, `GET /v1/health`). |
| `gesso.php` | Shared settings: `spec.base_path` points the extension at `openapi/`. |
| `phpunit.xml.dist` | Minimal PHPUnit config that registers `OpenApiCoverageExtension`; it reads `gesso.php` beside it. |
| `tests/TestCase.php` | Base test case extending Orchestra Testbench, mixing in `ValidatesOpenApiSchema` and declaring sample routes. |
| `tests/Pest.php` | Pest configuration — `pest()->extend(TestCase::class)->in('Feature')` so every `it(...)` block under `tests/Feature` inherits the harness. |
| `tests/Feature/PetsContractTest.php` | Sample tests demonstrating the public expectation API. |

The `expect(...)->toMatchOpenApiResponse()` and
`expect(...)->toMatchOpenApiRequest()` expectations are auto-registered
by the library's `composer.json` `autoload.files` entry — there is no
explicit `use` import or boot step in your test files.

## Adapting to your project

In a real Laravel app you don't need most of `tests/TestCase.php` — your
existing `Tests\TestCase` already exists. The only changes the library
asks for are:

1. `ValidatesOpenApiSchema` on the test case, in the class or with
   `pest()->extend(...)->use(...)` in `tests/Pest.php`.
2. The PHPUnit extension in `phpunit.xml`. It points the spec loader at
   `spec.base_path` of the root `gesso.php`.
3. `spec.default` in the root `gesso.php` for the spec the suite validates
   against (the example overrides `openApiSpec()` instead, because Testbench
   boots its own skeleton app).

Then the Pest expectations are available everywhere:

```php
expect($response)->toMatchOpenApiResponse();
expect($request)->toMatchOpenApiRequest();
```

See the [Pest plugin guide](../../docs/pest-plugin.md) for the full
per-call argument reference.
