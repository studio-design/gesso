<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use LogicException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Laravel\ExploresOpenApiEndpoint;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_map;
use function dirname;
use function implode;
use function is_string;
use function preg_match;

class WholeSpecExplorationIntegrationTest extends TestCase
{
    use ExploresOpenApiEndpoint;
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__, 2) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        config()->set('gesso.spec.default', 'whole-spec-exploration');
        config()->set('gesso.laravel.auto_assert', true);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function provideDocumented_raw_dispatch_preserves_generated_json_typesCases(): iterable
    {
        yield 'empty object' => ['/object'];
        yield 'array' => ['/array'];
        yield 'nested empty object' => ['/nested'];
    }

    #[Test]
    public function dispatches_generated_cases_through_laravel_and_records_coverage(): void
    {
        $summary = $this->exploreSpec(casesPerOperation: 2, seed: 5)
            ->includeOperations(['listPets', 'createPet'])
            ->dispatchUsing(function (ExploredCase $case): TestResponse {
                return match ($case->method) {
                    HttpMethod::GET => $this->get($case->uri(), $case->headers),
                    HttpMethod::POST => $this->call(
                        'POST',
                        $case->uri(),
                        cookies: $case->cookies,
                        server: $this->transformHeadersToServerVars(['Content-Type' => 'application/json', ...$case->headers]),
                        content: $case->bodyAsJson(),
                    ),
                    default => throw new LogicException('Unexpected method in Laravel exploration example.'),
                };
            })
            ->assertResponseUsing(static function (mixed $response): void {
                self::assertInstanceOf(TestResponse::class, $response);
                $response->assertSuccessful();
            })
            ->assertResponses();

        $this->assertSame(2, $summary->executedOperations);
        $this->assertSame(4, $summary->executedCases);
        $covered = OpenApiCoverageTracker::current()->getCoveredOn()['whole-spec-exploration'] ?? [];
        $this->assertArrayHasKey('GET /pets', $covered);
        $this->assertArrayHasKey('POST /pets', $covered);
    }

    #[Test]
    #[DataProvider('provideDocumented_raw_dispatch_preserves_generated_json_typesCases')]
    public function documented_raw_dispatch_preserves_generated_json_types(string $path): void
    {
        config()->set('gesso.spec.default', 'generated-body-boundaries');
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->exploreEndpoint('POST', $path, cases: 1, seed: 560)
            ->each(function (ExploredCase $case): void {
                $wire = $case->bodyAsJson();
                if ($case->matchedPath === '/object') {
                    $this->assertSame('{}', $wire);
                }
                $this->call(
                    'POST',
                    $case->uri(),
                    cookies: $case->cookies,
                    server: $this->transformHeadersToServerVars(['Content-Type' => 'application/json', ...$case->headers]),
                    content: $wire,
                )->assertOk()->assertContent($wire);
            });
    }

    #[Test]
    public function the_trait_writes_queries_laravel_reads_in_full(): void
    {
        // #809: the trait's cases are in QuerySyntax::Php, so `call()` hands
        // the route every element, and the declared style elsewhere.
        config()->set('gesso.spec.default', 'parameter-styles');
        config()->set('gesso.laravel.auto_assert', false);
        config()->set('gesso.laravel.auto_validate_request', true);

        foreach ($this->exploreEndpoint('GET', '/query/form/explode/array', cases: 3, seed: 7) as $case) {
            $this->assertSame(array_map(strval(...), $case->query['color']), $this->get($case->uri())->json('color'));
        }
        foreach ($this->exploreEndpoint('GET', '/query/form/flat/array', cases: 3, seed: 7) as $case) {
            $this->assertSame(implode(',', $case->query['color']), $this->get($case->uri())->json('color'));
        }
        foreach ($this->exploreEndpoint('GET', '/query/form/explode/object', cases: 3, seed: 7) as $case) {
            $this->assertSame(array_map(strval(...), (array) $case->query['color']), $this->get($case->uri())->json());
        }
    }

    #[Test]
    public function cookie_cases_reach_the_route_as_cookies(): void
    {
        // #929: a cookie mutation travels in the case's cookie map, so a
        // route that reads $request->cookie() rejects it.
        config()->set('gesso.spec.default', 'fuzz-cookie-parameters');
        config()->set('gesso.laravel.auto_assert', false);
        config()->set('gesso.laravel.auto_validate_request', false);

        foreach ($this->exploreInvalidEndpoint('GET', '/c', [4], cases: 3, seed: 7) as $case) {
            $this->call('GET', $case->uri(), cookies: $case->cookies)->assertStatus(422);
        }
        foreach ($this->exploreEndpoint('GET', '/c', cases: 3, seed: 7) as $case) {
            $this->call('GET', $case->uri(), cookies: $case->cookies)->assertOk();
        }
    }

    #[Test]
    public function array_only_json_helper_cannot_send_an_empty_object(): void
    {
        config()->set('gesso.spec.default', 'body-boundaries');
        config()->set('gesso.laravel.auto_validate_request', true);
        $this->expectException(AssertionFailedError::class);
        $this->postJson('/object', []);
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        Route::get('/pets', static fn() => response()->noContent(200));
        Route::post('/pets', static fn() => response()->noContent(201));
        Route::get('/c', static function (Request $request) {
            $n = $request->cookie('n');

            return response()->noContent($n === null || (is_string($n) && preg_match('/^-?\d+$/', $n) === 1 && (int) $n <= 5) ? 200 : 422);
        });
        foreach (['/query/form/explode/array', '/query/form/flat/array', '/query/form/explode/object'] as $path) {
            Route::get($path, static fn(Request $request) => response()->json($request->query()));
        }
        foreach (['/object', '/array', '/nested'] as $path) {
            Route::post($path, static fn(Request $request) => response($request->getContent(), 200, ['Content-Type' => 'application/json']));
        }
    }
}
