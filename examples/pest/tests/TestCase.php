<?php

declare(strict_types=1);

namespace Examples\Pest\Tests;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase as TestbenchTestCase;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;

/**
 * Your own `Tests\TestCase` needs none of this. The spec override, the provider
 * and the routes are here because Testbench boots a skeleton application, which
 * does not see the `gesso.php` of this directory. The PHPUnit extension does: it
 * reads the file and points the spec loader at `openapi/`.
 */
class TestCase extends TestbenchTestCase
{
    use ValidatesOpenApiSchema;

    protected function openApiSpec(): string
    {
        return 'petstore';
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        // Closure routes keep the example focused. In your real Laravel
        // project these would typically be controller actions:
        //   Route::get('/v1/pets', [PetController::class, 'index']);
        // The library validates the response after Laravel dispatches —
        // independent of how the route resolved — so the contract tests
        // look identical either way.
        Route::get('/v1/pets', static fn() => response()->json([
            'data' => [
                ['id' => 1, 'name' => 'Fido', 'tag' => null],
                ['id' => 2, 'name' => 'Buddy', 'tag' => 'good-boy'],
            ],
        ]));

        Route::post('/v1/pets', static fn() => response()->json(
            ['data' => ['id' => 42, 'name' => request()->json('name'), 'tag' => null]],
            201,
        ));

        // /v1/health is documented in petstore.json with a 200 response only.
        // The route deliberately returns 503 so the example can demonstrate
        // the skipResponseCodes named argument on toMatchOpenApiResponse().
        Route::get('/v1/health', static fn() => response()->json(
            ['error' => 'service unavailable'],
            503,
        ));
    }
}
