# Laravel quickstart

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit
# If your document is YAML:
composer require --dev symfony/yaml
```

Put the settings in `gesso.php` in the application root. The Laravel service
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
        'names' => ['petstore'],
    ],
];
```

Add `ValidatesOpenApiSchema` to your base test case, then assert a normal Laravel response:

```php
$response = $this->getJson('/pets');
$response->assertOk();
$this->assertOpenApiResponse($response);
```

That is enough to validate. For the coverage report, the CI gates and the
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

Its second test switches on `auto_assert` and `auto_validate_request` for one test, demonstrating validation without an explicit assertion; set `laravel.auto_assert` / `laravel.auto_validate_request` in `gesso.php` to enable them suite-wide. The PHPUnit extension prints coverage for both tests.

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
