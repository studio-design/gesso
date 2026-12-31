# Core / PHPUnit quickstart

```bash
composer require --dev "studio-design/gesso:^3.0@beta" phpunit/phpunit
```

Put the shared settings in a root `gesso.php` and register the extension in
`phpunit.xml`, which reads that file. The extension configures the spec loader and prints
the coverage report; without it the first validation call throws
`OpenApiSpecLoader base path not configured`:

```php
<?php
// gesso.php, beside phpunit.xml

declare(strict_types=1);

return [
    'spec' => [
        'base_path' => 'openapi',
        'names' => ['petstore'],
    ],
];
```

```xml
<extensions>
    <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>
</extensions>
```

Save the [example spec](https://github.com/studio-design/gesso/blob/main/examples/core/openapi/petstore.json)
as `openapi/petstore.json` and the following test as `tests/PetContractTest.php`.
The validator records coverage automatically.

Require `Success` when the test must actually check the response. A skipped
response also returns `true` from `isValid()`. The diagnostic below includes
`skip_reason` for a skip and the failure codes and JSON pointers for a mismatch.

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\JsonValidationResultRenderer;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;

final class PetContractTest extends TestCase
{
    public function test_pet_list_matches_the_contract(): void
    {
        $result = (new OpenApiResponseValidator())->validate(
            'petstore', 'GET', '/pets', 200,
            DecodedBody::present([['id' => 1, 'name' => 'Fido']]),
            'application/json',
        );

        $diagnostic = $result->outcome() === OpenApiValidationOutcome::Success
            ? ''
            : JsonValidationResultRenderer::render($result);

        self::assertSame(OpenApiValidationOutcome::Success, $result->outcome(), $diagnostic);
    }
}
```

Run `vendor/bin/phpunit tests/PetContractTest.php`. To try the
[complete example](https://github.com/studio-design/gesso/tree/main/examples/core)
in a Gesso checkout, run these commands in `examples/core`.

```bash
composer install
composer test
```

Expect one covered response and zero skips. To check the failure path,
temporarily change the integer `1` to the string `'bad'`. The diagnostic
should show [GSO212](../failure-codes.md#gso212) at `/0/id`. Restore the
integer and run the test again.

For applications using PSR-7 messages, continue with the [PSR-7 guide](../psr7.md). `OpenApiPsr7Validator` records coverage itself.
