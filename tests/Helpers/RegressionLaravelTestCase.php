<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Helpers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function dirname;
use function getenv;
use function response;

/**
 * The application a written regression test runs against, in its own
 * process: broken, or fixed when `GESSO_REGRESSION_FIXED=1`.
 */
abstract class RegressionLaravelTestCase extends TestCase
{
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        config()->set('gesso.spec.default', 'fuzz-regression');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        $fixed = getenv('GESSO_REGRESSION_FIXED') === '1';
        Route::get('/things', static fn() => response()->json(['id' => $fixed ? 1 : 'one']));
        Route::post('/items', static fn(Request $request) => response('', !$fixed && $request->has(['b', 'c']) ? 500 : 201));
    }
}
