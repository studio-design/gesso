# Pest quickstart

For a Laravel application. Install both packages, then let Pest create `tests/Pest.php`:

```bash
composer require --dev "studio-design/gesso:^3.0@beta" pestphp/pest --with-all-dependencies
vendor/bin/pest --init
```

`--with-all-dependencies` lets Composer change the locked PHPUnit to a version
that Pest accepts, as in [Pest's own installation guide](https://pestphp.com/docs/installation).

Put your OpenAPI document in `openapi/petstore.json` and name it in a root `gesso.php`:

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

Pest runs on PHPUnit, so the PHPUnit extension reads that file and prints the coverage
report. Register it in `phpunit.xml`, before `</phpunit>`:

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

`pest --init` wrote a `pest()->extend(...)` block to `tests/Pest.php`. Add
`ValidatesOpenApiSchema` to that block. It checks every request and response of
the tests in the folder, and the expectations need it:

```php
pest()->extend(Tests\TestCase::class)
    ->use(Studio\Gesso\Laravel\ValidatesOpenApiSchema::class)
    ->in('Feature');
```

Laravel's `tests/Feature/ExampleTest.php` requests `GET /`, which an API document
usually lacks, so it now fails with `GSO101`. Delete it, or put
`$this->withoutValidation()` before the call.

Check a response of your application:

```php
<?php
// tests/Feature/PetsTest.php

it('lists pets as documented', function () {
    $this->getJson('/api/pets')->assertOk();
});
```

`vendor/bin/pest` now passes and reports which documented endpoints the tests covered:

```text
[petstore] endpoints: 1/1 fully covered (100%), 0 partial, 0 uncovered
```

`vendor/bin/pest --parallel` neither prints that report nor checks a coverage
threshold. Run `vendor/bin/gesso coverage:merge` after it; see
[Parallel test runners](../parallel.md).

The runnable [`examples/pest`](https://github.com/studio-design/gesso/tree/main/examples/pest) project includes response and request expectations and is executed in CI. See the [Pest guide](../pest-plugin.md) for the supported expectation arguments.
