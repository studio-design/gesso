<?php

declare(strict_types=1);

namespace Examples\Laravel\Tests;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

final class PetContractTest extends TestCase
{
    use ValidatesOpenApiSchema;

    public function test_the_trait_validates_the_request_and_the_response(): void
    {
        $this->getJson('/pets')->assertOk();
    }

    public function test_explicit_response_assertion(): void
    {
        // Per-test switch. To validate only what a test asserts in the whole suite,
        // set `laravel.auto_assert` / `laravel.auto_validate_request` to false in gesso.php.
        config()->set('gesso.laravel.auto_assert', false);
        config()->set('gesso.laravel.auto_validate_request', false);

        $response = $this->getJson('/pets');

        $response->assertOk();
        $this->assertOpenApiResponse($response);
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    // A real app sets `spec.default` in its root gesso.php. Testbench boots a
    // skeleton app elsewhere, so the example names the spec here instead; the
    // PHPUnit extension loads it from the gesso.php beside phpunit.xml.dist.
    protected function openApiSpec(): string
    {
        return 'petstore';
    }

    protected function defineRoutes($router): void
    {
        Route::get('/pets', static fn() => response()->json([
            ['id' => 1, 'name' => 'Fido'],
        ]));
    }
}
