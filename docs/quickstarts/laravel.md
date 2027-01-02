# Laravel quickstart

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit
# If your document is YAML:
composer require --dev symfony/yaml
```

Put your OpenAPI document in the application root as `openapi.yaml`, `openapi.yml`
or `openapi.json`. A document [with another name or place](#a-document-elsewhere)
needs a `gesso.php`.

Add `ValidatesOpenApiSchema` to the test case of your API tests:

```php
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

abstract class ApiTestCase extends TestCase
{
    use ValidatesOpenApiSchema;
}
```

Every request that such a test sends is now checked against the document, and so
is every response. A test needs no extra assertion:

```php
$this->getJson('/pets')->assertOk();
```

A request to a path that the document lacks fails with `GSO101`. Pages that are not
part of the API, such as `GET /` in Laravel's `ExampleTest`, belong in a test case
without the trait. For a single test use
[`#[SkipOpenApi]`](../setup.md#opting-out-with-skipopenapi), and for a single call
`$this->withoutValidation()`. A test that signs in with `actingAs()` sends no
credentials; Gesso
[stands in for them](../setup.md#auto-inject-dummy-credentials).

To check only the responses you name, set `laravel.auto_assert` and
`laravel.auto_validate_request` to `false` in `gesso.php` and call
`$this->assertOpenApiResponse($response)`.

## A document elsewhere

Name the document in `gesso.php` in the application root. The Laravel service
provider and the PHPUnit extension both read it, so there is no
`config/gesso.php` to publish:

```php
<?php
// gesso.php, beside phpunit.xml

declare(strict_types=1);

return [
    'spec' => [
        'base_path' => 'openapi',
        'default' => 'petstore',
    ],
];
```

## Coverage

For the coverage report, the CI gates and the
baselines, register the PHPUnit extension in `phpunit.xml`:

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

The complete [`examples/laravel`](https://github.com/studio-design/gesso/tree/main/examples/laravel) fixture installs and runs in CI:

```bash
composer test
```

Its first test relies on the trait alone, and its second one switches the automatic validation off and asserts explicitly. The PHPUnit extension prints coverage for both tests.

`php artisan test --parallel` neither prints that report nor checks a coverage
threshold. Run `vendor/bin/gesso coverage:merge` after it; see
[Parallel test runners](../parallel.md).

To send a body a PHP array cannot express (the empty object `{}`), use
`$this->jsonRaw('PATCH', '/pets/1', '{}')`; see
[raw JSON request bodies](../setup.md#raw-json-request-bodies-with-jsonraw).

Already generating your spec with Scramble? Follow the
[Scramble integration recipe](../recipes/scramble.md) to validate generated
contracts, cover 401/404/422 responses, and gate untested contract changes in CI.

Working with a coding agent? `php artisan boost:install` offers Gesso's
[agent skill](../agents.md#install-the-skill) to projects that use Laravel Boost.

Receiving webhooks or callbacks from a provider? Name the Path Item with
`$this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))` before the call;
see [Webhooks and callbacks](../webhooks-and-callbacks.md).
