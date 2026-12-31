<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_column;
use function dirname;

/**
 * The receiving side of webhooks and callbacks: the app exposes a URL the
 * spec does not list under `paths`, and `withOpenApiTarget()` names the
 * Path Item its traffic is validated against.
 */
class WithOpenApiTargetIntegrationTest extends TestCase
{
    use ValidatesOpenApiSchema;

    private const HEADERS = ['X-Signature' => 'sha256=abc', 'X-Api-Key' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__, 2) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        config()->set('gesso.spec.default', 'webhooks-callbacks-3.1');
        // The target validates without the switches.
        config()->set('gesso.laravel.auto_assert', false);
        config()->set('gesso.laravel.auto_validate_request', false);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function autoValidation(): iterable
    {
        yield 'auto validation on' => [true];
        yield 'auto validation off' => [false];
    }

    #[Test]
    #[DataProvider('autoValidation')]
    public function a_valid_delivery_passes_whatever_the_auto_switches_say(bool $auto): void
    {
        $this->autoValidate($auto);

        $this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))
            ->postJson('/receiver/pets', ['id' => 1, 'name' => 'Rex'], self::HEADERS)
            ->assertOk();
    }

    #[Test]
    #[DataProvider('autoValidation')]
    public function an_invalid_payload_fails_whatever_the_auto_switches_say(bool $auto): void
    {
        $this->autoValidate($auto);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed for POST #/webhooks/newPet (spec: webhooks-callbacks-3.1)');

        $this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))
            ->postJson('/receiver/pets', ['id' => 'one'], self::HEADERS);
    }

    #[Test]
    public function an_invalid_acknowledgement_fails_the_response_side(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed for POST #/webhooks/newPet');

        $this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))
            ->postJson('/receiver/pets?bad=1', ['id' => 1, 'name' => 'Rex'], self::HEADERS);
    }

    #[Test]
    public function a_request_only_webhook_drops_the_response_side(): void
    {
        $this->withOpenApiTarget(OpenApiPathItem::webhook('petDeleted'))
            ->withoutResponseValidation()
            ->postJson('/receiver/pets', ['id' => 3])
            ->assertOk();

        $this->expectException(AssertionFailedError::class);
        $this->withOpenApiTarget(OpenApiPathItem::webhook('petDeleted'))
            ->withoutResponseValidation()
            ->postJson('/receiver/pets', ['id' => 'x']);
    }

    #[Test]
    public function the_target_applies_to_the_next_call_only(): void
    {
        $this->autoValidate(true);
        $this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))
            ->postJson('/receiver/pets', ['id' => 1, 'name' => 'Rex'], self::HEADERS);

        // The receiver URL is not under `paths`, so a plain call fails path matching.
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No matching path found');

        $this->postJson('/receiver/pets', ['id' => 1, 'name' => 'Rex'], self::HEADERS);
    }

    #[Test]
    public function a_followed_redirect_does_not_take_the_target_of_the_original_request(): void
    {
        $this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))
            ->followingRedirects()
            ->postJson('/receiver/redirect', ['id' => 1, 'name' => 'Rex'], self::HEADERS)
            ->assertOk();
    }

    #[Test]
    public function a_target_of_a_call_that_threw_does_not_leak_into_the_next_call(): void
    {
        $this->withoutExceptionHandling();

        try {
            $this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))->postJson('/receiver/boom', []);
            $this->fail('The route should have thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        // Auto validation is off and no target was set for this call.
        $this->postJson('/receiver/pets', [])->assertOk();
    }

    #[Test]
    public function a_callback_target_validates_the_callback_operation(): void
    {
        $target = OpenApiPathItem::callback('POST', '/subscribe', 'onData', '{$request.query.callbackUrl}/data');

        $this->withOpenApiTarget($target)->postJson('/receiver/data', ['value' => 2])->assertOk();
        $this->assertSame(1, array_column(OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-callbacks-3.1')['endpoints'], null, 'endpoint')['POST #/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1data']['responses'][0]['hits']);

        $this->expectException(AssertionFailedError::class);
        $this->withOpenApiTarget($target)->postJson('/receiver/data', ['value' => 'x']);
    }

    #[Test]
    #[SkipOpenApi]
    public function a_target_dispatch_is_neither_enforced_nor_recorded_as_a_skip(): void
    {
        $this->autoValidate(true);
        config()->set('gesso.laravel.require_skip_reason', 'fail');
        // The explicit-assert advisory of the attribute is not the subject here.
        self::$skipWarningHandler = static function (): void {};

        try {
            $this->withOpenApiTarget(OpenApiPathItem::webhook('newPet'))
                ->postJson('/receiver/pets', ['id' => 1, 'name' => 'Rex'], self::HEADERS)
                ->assertOk();
        } finally {
            self::$skipWarningHandler = null;
        }

        $this->assertSame(0, OpenApiCoverageTracker::current()->computeCoverageOn('webhooks-callbacks-3.1')['attributeSkippedRequests']);
    }

    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        Route::post('/receiver/pets', static fn() => response()->json(
            request()->query('bad') === '1' ? ['received' => 'yes'] : ['received' => true],
            200,
            ['X-Ack' => '1'],
        ));
        Route::post('/receiver/data', static fn() => response()->json(['ack' => true]));
        Route::post('/receiver/redirect', static fn() => redirect('/receiver/done'));
        Route::get('/receiver/done', static fn() => response()->json(['received' => true], 200, ['X-Ack' => '1']));
        Route::post('/receiver/boom', static fn() => throw new RuntimeException('boom'));
    }

    private function autoValidate(bool $on): void
    {
        config()->set('gesso.laravel.auto_assert', $on);
        config()->set('gesso.laravel.auto_validate_request', $on);
    }
}
