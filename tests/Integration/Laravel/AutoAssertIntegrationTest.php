<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function dirname;

/**
 * Exercises the full `$this->get()` / `$this->post()` → Laravel kernel →
 * `MakesHttpRequests::createTestResponse` → trait override pipeline under a
 * real Testbench app. Complements the unit tests (which call
 * `maybeAutoAssertOpenApiSchema` directly) by proving the framework-boundary
 * integration — the trait-provided `createTestResponse` actually wins over
 * the one Laravel merges in from `MakesHttpRequests`.
 */
class AutoAssertIntegrationTest extends TestCase
{
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__, 2) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        config()->set('gesso.spec.default', 'petstore-3.0');
        // Bare #[SkipOpenApi] here is the subject, not a missing reason (issue #741).
        config()->set('gesso.laravel.require_skip_reason', 'off');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function auto_assert_true_validates_get_response(): void
    {
        config()->set('gesso.laravel.auto_assert', true);

        $response = $this->get('/v1/pets');
        $response->assertOk();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('petstore-3.0', $covered);
        $this->assertArrayHasKey('GET /v1/pets', $covered['petstore-3.0']);
    }

    #[Test]
    public function auto_assert_rejects_unsupported_openapi_version(): void
    {
        config()->set('gesso.spec.default', 'unsupported-version');
        config()->set('gesso.laravel.auto_assert', true);

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage("Unsupported OpenAPI version: '3.3.0' (string)");

        $this->get('/v1/pets');
    }

    #[Test]
    public function auto_assert_true_validates_post_response(): void
    {
        // Pins POST specifically: the hook is verb-agnostic in theory, but a
        // regression that guards createTestResponse behind `method === 'GET'`
        // would otherwise go undetected.
        config()->set('gesso.laravel.auto_assert', true);

        $response = $this->postJson('/v1/pets', ['name' => 'Buddy']);
        $response->assertCreated();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('POST /v1/pets', $covered['petstore-3.0'] ?? []);
    }

    #[Test]
    public function auto_assert_true_raises_on_schema_mismatch(): void
    {
        config()->set('gesso.laravel.auto_assert', true);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed');

        $this->get('/v1/pets?bad=1');
    }

    #[Test]
    public function auto_assert_false_does_not_validate(): void
    {
        config()->set('gesso.laravel.auto_assert', false);
        config()->set('gesso.laravel.auto_validate_request', false);

        $response = $this->get('/v1/pets?bad=1');
        $response->assertOk();

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function the_trait_alone_validates_the_response(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed');

        $this->get('/v1/pets?bad=1');
    }

    #[Test]
    public function auto_assert_with_invalid_config_value_fails_loudly(): void
    {
        // Common user mistake: config value is a non-boolean-compatible value
        // (e.g. typo in a cast). The trait must surface this as a clear test
        // failure rather than silently treating it as "off".
        config()->set('gesso.laravel.auto_assert', 'definitely-not-a-bool');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('auto_assert must be a boolean');

        $this->get('/v1/pets');
    }

    #[Test]
    public function auto_assert_accepts_string_true_as_truthy(): void
    {
        // env('X') returns strings — `'auto_assert' => env('AUTO_ASSERT')`
        // would yield "true" (not boolean true). FILTER_VALIDATE_BOOLEAN
        // treats this as truthy, so the user isn't punished for common
        // env-var wiring.
        config()->set('gesso.laravel.auto_assert', 'true');

        $response = $this->get('/v1/pets');
        $response->assertOk();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('GET /v1/pets', $covered['petstore-3.0'] ?? []);
    }

    #[Test]
    public function explicit_assert_after_auto_assert_is_idempotent(): void
    {
        config()->set('gesso.laravel.auto_assert', true);

        $response = $this->get('/v1/pets');
        $this->assertOpenApiResponse($response);

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertCount(1, $covered['petstore-3.0'] ?? []);
    }

    #[Test]
    #[OpenApiSpec('petstore-3.1')]
    public function method_level_attribute_resolves_spec_for_auto_assert(): void
    {
        // default_spec is set to petstore-3.0 in setUp, but this method is
        // decorated with #[OpenApiSpec('petstore-3.1')] — auto-assert must
        // respect the attribute and record coverage under 3.1, not 3.0.
        config()->set('gesso.laravel.auto_assert', true);

        $response = $this->get('/v1/pets');
        $response->assertOk();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('petstore-3.1', $covered);
        $this->assertArrayNotHasKey('petstore-3.0', $covered);
    }

    #[Test]
    #[OpenApiSpec('openapi-3.2')]
    public function openapi_32_plain_operation_works_through_laravel_auto_assert(): void
    {
        config()->set('gesso.laravel.auto_assert', true);

        $response = $this->get('/v1/pets');
        $response->assertOk();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('openapi-3.2', $covered);
        $this->assertArrayHasKey('GET /v1/pets', $covered['openapi-3.2']);
    }

    #[Test]
    #[SkipOpenApi(reason: 'intentional spec violation for test')]
    public function skip_open_api_attribute_opts_method_out_of_auto_assert(): void
    {
        // Would normally fail auto-assert because ?bad=1 returns {wrong_key:...}
        // which violates the spec. #[SkipOpenApi] must prevent that failure
        // AND stop coverage recording.
        config()->set('gesso.laravel.auto_assert', true);

        $response = $this->get('/v1/pets?bad=1');
        $response->assertOk();

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    #[SkipOpenApi]
    public function skip_open_api_attribute_opts_post_out_of_auto_assert(): void
    {
        // Guard against a regression that only checks skip on GET. The hook
        // is verb-agnostic in theory, but a bug that validated POST bodies
        // before consulting skip would only be caught here.
        config()->set('gesso.laravel.auto_assert', true);

        $response = $this->postJson('/v1/pets', ['name' => 'Buddy']);
        $response->assertCreated();

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    #[SkipOpenApi]
    public function a_dispatch_through_both_hooks_records_one_skip(): void
    {
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->get('/v1/pets?bad=1')->assertOk();
        $this->get('/v1/pets?bad=1')->assertOk();

        $result = OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0');
        $this->assertSame(2, $result['attributeSkippedRequests']);
        $this->assertSame([], OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    #[SkipOpenApi]
    #[OpenApiSpec('whole-spec-exploration')]
    public function a_head_dispatch_is_recorded_under_its_operation(): void
    {
        config()->set('gesso.laravel.auto_assert', true);

        $this->call('HEAD', '/pets')->assertOk();

        // HttpMethod has no HEAD case; the raw dispatch method still finds
        // the declared `head` operation.
        $this->assertSame(
            [['operation' => 'HEAD /pets', 'reason' => null, 'requests' => 1]],
            OpenApiCoverageTracker::current()->attributeSkipRowsOn('whole-spec-exploration'),
        );
        // Coverage does not list HEAD operations, so the report counts the
        // skip without an operation rather than dropping it.
        $this->assertSame(
            [['reason' => null, 'requests' => 1]],
            OpenApiCoverageTracker::current()->computeCoverageOn('whole-spec-exploration')['unmatchedAttributeSkips'],
        );
    }

    #[Test]
    #[SkipOpenApi]
    public function fail_mode_fails_a_real_dispatch(): void
    {
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.laravel.require_skip_reason', 'fail');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO002] ' . self::class . '::fail_mode_fails_a_real_dispatch is marked #[SkipOpenApi] without a reason.');

        $this->get('/v1/pets');
    }

    #[Test]
    public function without_validation_skips_next_http_call_only(): void
    {
        // Proves the fluent chain works through Laravel's actual HTTP helpers:
        // withoutValidation() returns $this, then get() on the same instance
        // sees the flag. The /v1/pets?bad=1 route returns a spec-violating
        // body — auto-assert would otherwise fail.
        config()->set('gesso.laravel.auto_assert', true);

        $response = $this->withoutValidation()->get('/v1/pets?bad=1');
        $response->assertOk();

        // No coverage from the skipped call.
        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function without_validation_flag_resets_after_one_http_call(): void
    {
        // Core guarantee from issue #41. First call consumes the flag; the
        // second identical call must re-validate and fail. Without proper
        // reset, the second call would silently pass.
        config()->set('gesso.laravel.auto_assert', true);

        $this->withoutValidation()->get('/v1/pets?bad=1')->assertOk();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed');

        $this->get('/v1/pets?bad=1');
    }

    #[Test]
    public function without_response_validation_skips_next_http_call(): void
    {
        config()->set('gesso.laravel.auto_assert', true);

        config()->set('gesso.laravel.auto_validate_request', false);

        $response = $this->withoutResponseValidation()->get('/v1/pets?bad=1');
        $response->assertOk();

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function without_request_validation_still_runs_response_auto_assert(): void
    {
        // withoutRequestValidation is a forward-looking hook — it must NOT
        // suppress the response-side validation that already runs today. The
        // /v1/pets?bad=1 body violates the spec, so auto-assert should still
        // fail.
        config()->set('gesso.laravel.auto_assert', true);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed');

        $this->withoutRequestValidation()->get('/v1/pets?bad=1');
    }

    #[Test]
    public function skip_response_code_suppresses_undocumented_status_end_to_end(): void
    {
        // End-to-end smoke test: fluent chain survives Laravel's HTTP
        // dispatcher → createTestResponse hook. /v1/health defines only 200
        // in the spec, so a 503 there would fail "Status code not defined"
        // once config-level 5xx skipping is disabled. skipResponseCode(503)
        // must suppress that. Unit tests exercise maybeAutoAssertOpenApiSchema
        // directly — only this test proves the flag reaches the trait from
        // the framework boundary.
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.validation.skip_response_codes', []);

        $response = $this->skipResponseCode(503)->get('/v1/health');
        $response->assertStatus(503);

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('GET /v1/health', $covered['petstore-3.0'] ?? []);
    }

    #[Test]
    public function skip_response_code_flag_resets_end_to_end(): void
    {
        // Per-request semantics through the real framework path: first call
        // consumes the flag, second identical call must fail because no
        // config-level skip is in effect.
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.validation.skip_response_codes', []);

        $this->skipResponseCode(503)->get('/v1/health')->assertStatus(503);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Status code 503 not defined');

        $this->get('/v1/health');
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        Route::get('/v1/pets', static function () {
            $bad = request()->query('bad') === '1';

            return response()->json(
                $bad
                    ? ['wrong_key' => 'value']
                    : ['data' => [['id' => 1, 'name' => 'Fido', 'tag' => null]]],
            );
        });

        Route::post('/v1/pets', static fn() => response()->json(
            ['data' => ['id' => 42, 'name' => 'Buddy', 'tag' => null]],
            201,
        ));

        Route::get('/pets', static fn() => response()->json([]));

        // 503 on a path whose spec only defines 200 — exercises the
        // "Status code not defined" suppression path through the real
        // framework boundary for skipResponseCode() integration tests.
        Route::get('/v1/health', static fn() => response()->json(
            ['error' => 'service unavailable'],
            503,
        ));
    }
}
