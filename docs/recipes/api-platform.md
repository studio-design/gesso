# Validate every API Platform test request

API Platform generates an OpenAPI document from your resources. Gesso can check
every request your functional tests send, and every response they get back,
against that document, without an assertion in each test.

CI tests this path with Symfony's `KernelBrowser`. API Platform's test client
sends each request through that same `KernelBrowser`, so it reaches the same
check; CI does not run an API Platform application.

## Export the spec

Write the document to a file the tests read, and regenerate it whenever the
resources change (for example as a Composer script run before the tests):

```bash
bin/console api:openapi:export --output=openapi/api.json
```

## Configure Gesso

Put a `gesso.php` in the project directory (`%kernel.project_dir%`, beside
`phpunit.xml`):

```php
<?php

declare(strict_types=1);

return [
    'spec' => [
        'base_path' => 'openapi',
        'default' => 'api',
    ],
    'symfony' => [
        'auto_assert' => true,
        'auto_validate_request' => true,
    ],
];
```

Register the PHPUnit extension in `phpunit.xml` as in the
[Symfony quickstart](../quickstarts/symfony.md), and the bundle for the test
environment in `config/bundles.php`:

```php
Studio\Gesso\Symfony\GessoBundle::class => ['test' => true],
```

## Use the trait

```php
use ApiPlatform\Symfony\Bundle\Test\ApiTestCase; // ApiPlatform\Test\ApiTestCase on 5.x
use Studio\Gesso\Symfony\ValidatesOpenApiExchanges;

final class BooksTest extends ApiTestCase
{
    use ValidatesOpenApiExchanges;

    public function test_list_books(): void
    {
        static::createClient()->request('GET', '/books');

        $this->assertResponseIsSuccessful();
    }
}
```

A request or response that does not match the spec fails the test at the
`request()` line. The API Platform client reboots the kernel before each
request; validation keeps working across reboots.

To opt out, use `#[SkipOpenApi]` on the method or class, or
`$this->withoutValidation()` (or `withoutRequestValidation()` /
`withoutResponseValidation()`) before one request. See
[Automatic validation](../contract-testing-symfony.md#automatic-validation) for
the rest of the behavior.
