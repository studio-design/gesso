<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function base64_encode;
use function dirname;
use function str_repeat;

/**
 * Complements the ValidatesOpenApiSchemaAutoValidateRequestTest unit test by
 * exercising the full `$this->postJson()` → Laravel kernel →
 * `MakesHttpRequests::createTestResponse` → trait override pipeline under a
 * real Testbench app. Unit tests drive the hook directly; this file proves
 * the hook actually fires when a Laravel HTTP helper dispatches a request.
 */
class AutoValidateRequestIntegrationTest extends TestCase
{
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__, 2) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        config()->set('gesso.spec.default', 'petstore-3.0');
        // The request side alone, unless a test turns the response side on.
        config()->set('gesso.laravel.auto_assert', false);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function auto_validate_request_true_accepts_valid_post_body(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);

        $response = $this->postJson('/v1/pets', ['name' => 'Buddy']);
        $response->assertCreated();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('POST /v1/pets', $covered['petstore-3.0'] ?? []);
    }

    #[Test]
    public function auto_validate_request_true_raises_on_invalid_post_body(): void
    {
        // Missing required `name` field — the canonical request-side drift.
        // Proves the hook survives the Laravel HTTP helper chain.
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->postJson('/v1/pets', ['not_name' => 'x']);
    }

    #[Test]
    public function cookie_parameters_are_validated_as_the_application_sees_them(): void
    {
        // withCookie() encrypts the value for the EncryptCookies middleware;
        // the cookie parameter must be validated against the plain value.
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        config()->set('gesso.spec.default', 'cookie-parameter-styles');
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->withCookie('color', 'blue')->get('/cookie/form/explode/string')->assertOk();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO108]');

        $this->withCookie('color', 'red')->get('/cookie/form/explode/string');
    }

    #[Test]
    public function an_unencrypted_cookie_parameter_is_validated_as_sent(): void
    {
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        config()->set('gesso.spec.default', 'cookie-parameter-styles');
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->withUnencryptedCookie('color', 'blue')->get('/cookie/form/explode/string')->assertOk();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO108]');

        $this->withUnencryptedCookie('color', 'red')->get('/cookie/form/explode/string');
    }

    #[Test]
    public function a_missing_required_cookie_parameter_fails_request_validation(): void
    {
        config()->set('gesso.spec.default', 'cookie-parameter-styles');
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO108]');

        $this->get('/cookie/form/explode/string');
    }

    #[Test]
    public function json_raw_sends_an_empty_object_body_that_passes_an_object_schema(): void
    {
        // Issue #662: `patchJson($uri, [])` can only send `[]`; jsonRaw()
        // sends `{}` verbatim and still goes through auto-validation.
        config()->set('gesso.laravel.auto_validate_request', true);

        $response = $this->jsonRaw('PATCH', '/v1/pets/42', '{}');
        $response->assertOk();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('PATCH /v1/pets/{petId}', $covered['petstore-3.0'] ?? []);
    }

    #[Test]
    public function json_raw_empty_array_body_fails_an_object_schema(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->jsonRaw('PATCH', '/v1/pets/42', '[]');
    }

    #[Test]
    public function json_raw_headers_override_the_json_defaults(): void
    {
        config()->set('gesso.laravel.auto_validate_request', false);
        $seen = null;
        Route::post('/echo-content-type', static function (Request $request) use (&$seen) {
            $seen = [$request->header('Content-Type'), $request->header('Accept'), $request->getContent()];

            return response()->noContent();
        });

        $this->jsonRaw('POST', '/echo-content-type', '{"a":1}', ['CONTENT_TYPE' => 'application/merge-patch+json'])
            ->assertNoContent();

        $this->assertSame(['application/merge-patch+json', 'application/json', '{"a":1}'], $seen);
    }

    #[Test]
    public function the_trait_alone_validates_the_request(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->postJson('/v1/pets', ['not_name' => 'x']);
    }

    #[Test]
    public function the_trait_alone_fills_in_credentials_the_test_does_not_send(): void
    {
        $this->get('/v1/secure/bearer')->assertOk();

        $this->assertArrayHasKey('GET /v1/secure/bearer', OpenApiCoverageTracker::current()->getCoveredOn()['petstore-3.0'] ?? []);
    }

    #[Test]
    public function auto_validate_request_false_does_not_validate_invalid_body(): void
    {
        config()->set('gesso.laravel.auto_validate_request', false);

        $response = $this->postJson('/v1/pets', ['not_name' => 'x']);
        $response->assertCreated();

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function without_request_validation_skips_next_call_end_to_end(): void
    {
        // Fluent chain survives Laravel's dispatcher → createTestResponse
        // hook. Mirrors `without_validation_skips_next_http_call_only` for
        // the request side.
        config()->set('gesso.laravel.auto_validate_request', true);

        $response = $this->withoutRequestValidation()->postJson('/v1/pets', ['not_name' => 'x']);
        $response->assertCreated();

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function without_request_validation_flag_resets_after_one_call_end_to_end(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->withoutRequestValidation()
            ->postJson('/v1/pets', ['not_name' => 'x'])
            ->assertCreated();

        // Second identical call must re-validate — flag is per-call.
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->postJson('/v1/pets', ['not_name' => 'x']);
    }

    #[Test]
    public function bearer_credentials_mode_passes_bearer_endpoint_without_real_header(): void
    {
        // End-to-end for #69's second half: the test sets no Authorization,
        // but `laravel.auto_inject_dummy_credentials = 'bearer'` fills it in for the validator
        // so security validation does not false-fail.
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.laravel.auto_inject_dummy_credentials', 'bearer');

        $response = $this->get('/v1/secure/bearer');
        $response->assertOk();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('GET /v1/secure/bearer', $covered['petstore-3.0'] ?? []);
    }

    #[Test]
    public function auto_inject_off_still_fails_bearer_endpoint_without_header(): void
    {
        // Switched off, the test must send a real Authorization header.
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.laravel.auto_inject_dummy_credentials', false);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Authorization header is missing');

        $this->get('/v1/secure/bearer');
    }

    #[Test]
    public function both_hooks_enabled_runs_request_before_response_and_records_coverage_once(): void
    {
        // With both auto_assert and auto_validate_request on, the trait must
        // (1) run request validation first so the skipNextRequestValidation
        // flag is consumed at the right boundary, (2) record coverage only
        // once per (spec,method,path) despite both hooks calling the tracker,
        // and (3) both validations must see a consistent request/response.
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.laravel.auto_validate_request', true);

        $response = $this->postJson('/v1/pets', ['name' => 'Buddy']);
        $response->assertCreated();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('petstore-3.0', $covered);
        $this->assertArrayHasKey('POST /v1/pets', $covered['petstore-3.0']);
        // Tracker de-dupes by (spec,method,path) — exactly one entry, not two.
        $this->assertCount(1, $covered['petstore-3.0']);
    }

    #[Test]
    public function both_hooks_enabled_request_failure_takes_precedence(): void
    {
        // If both hooks are on and the request is invalid, the request-side
        // assertion fires first (before the response hook runs), so the
        // surfaced error is the request one. Response drift on the same call
        // does not override this.
        config()->set('gesso.laravel.auto_assert', true);
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->postJson('/v1/pets', ['not_name' => 'x']);
    }

    #[Test]
    public function required_multipart_body_accepts_an_uploaded_file(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $response = $this
            ->withHeader('Content-Type', 'multipart/form-data')
            ->post('/multipart-required', [
                'font_file' => UploadedFile::fake()->create('font.woff', 10, 'font/woff'),
            ]);

        $response->assertNoContent();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey(
            'POST /multipart-required',
            $covered['non-json-content-schema'] ?? [],
        );
    }

    #[Test]
    public function required_multipart_body_rejects_an_empty_request(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Request body is empty');

        $this
            ->withHeader('Content-Type', 'multipart/form-data')
            ->post('/multipart-required');
    }

    #[Test]
    public function required_multipart_body_ignores_parameters_added_by_the_controller(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Request body is empty');

        $this
            ->withHeaders([
                'Content-Type' => 'multipart/form-data',
                'X-Gesso-Mutate-Request' => 'add-parameter',
            ])
            ->post('/multipart-required');
    }

    #[Test]
    public function required_multipart_body_preserves_files_removed_by_the_controller(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $response = $this
            ->withHeaders([
                'Content-Type' => 'multipart/form-data',
                'X-Gesso-Mutate-Request' => 'remove-files',
            ])
            ->post('/multipart-required', [
                'font_file' => UploadedFile::fake()->create('font.woff', 10, 'font/woff'),
            ]);

        $response->assertNoContent();
    }

    #[Test]
    public function required_form_body_accepts_parsed_parameters(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $response = $this
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->post('/form-required', ['name' => 'Fido']);

        $response->assertNoContent();
    }

    #[Test]
    public function form_body_field_is_validated_against_its_declared_type(): void
    {
        // Issue #405: form values arrive as strings and are coerced to the
        // declared type, so a non-numeric `age` is a real contract failure
        // instead of a skipped body.
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('/age');

        $this
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->post('/form-required', ['name' => 'Fido', 'age' => 'three']);
    }

    #[Test]
    public function form_body_records_coverage_without_a_skip_reason(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $this
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->post('/form-required', ['name' => 'Fido', 'age' => '3'])
            ->assertNoContent();

        $state = OpenApiCoverageTracker::current()->exportStateOn();
        $entry = $state['specs']['non-json-content-schema']['POST /form-required'] ?? null;

        $this->assertNotNull($entry);
        $this->assertTrue($entry['requestReached']);
        $this->assertNull($entry['requestSkipReason']);
    }

    #[Test]
    public function multipart_part_content_type_must_match_the_encoding_object(): void
    {
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('application/pdf');

        $this
            ->withHeader('Content-Type', 'multipart/form-data')
            ->post('/multipart-encoded', [
                'avatar' => UploadedFile::fake()->create('avatar.pdf', 10, 'application/pdf'),
            ]);
    }

    #[Test]
    public function multipart_json_part_is_validated_against_its_subschema(): void
    {
        // league/openapi-psr7-validator#234: the JSON part is decoded through
        // encoding.contentType before its subschema applies.
        config()->set('gesso.laravel.auto_validate_request', true);
        config()->set('gesso.spec.default', 'non-json-content-schema');

        $this
            ->withHeader('Content-Type', 'multipart/form-data')
            ->post('/multipart-encoded', [
                'avatar' => UploadedFile::fake()->create('avatar.png', 10, 'image/png'),
                'meta' => '{"label": "hero"}',
            ])
            ->assertNoContent();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('/meta/label');

        $this
            ->withHeader('Content-Type', 'multipart/form-data')
            ->post('/multipart-encoded', [
                'avatar' => UploadedFile::fake()->create('avatar.png', 10, 'image/png'),
                'meta' => '{"label": 7}',
            ]);
    }

    #[Test]
    public function auto_validate_request_splits_non_exploded_query_arrays_before_decoding(): void
    {
        // https://github.com/studio-design/gesso/issues/436 — the logical
        // value ["owner,admin", "member"] keeps its %2C-encoded comma
        // distinguishable from the literal delimiter commas because the raw
        // QUERY_STRING reaches the validator through the Laravel adapter.
        config()->set('gesso.spec.default', 'psr7');
        config()->set('gesso.laravel.auto_validate_request', true);

        $response = $this->get('/filter?role=owner%2Cadmin,member');
        $response->assertNoContent();

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('GET /filter', $covered['psr7'] ?? []);
    }

    #[Test]
    public function auto_validate_request_reports_genuine_non_exploded_query_violations(): void
    {
        config()->set('gesso.spec.default', 'psr7');
        config()->set('gesso.laravel.auto_validate_request', true);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('query.role/1');

        $this->get('/filter?role=owner,bogus');
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        Route::post('/v1/pets', static fn() => response()->json(
            ['data' => ['id' => 42, 'name' => 'Buddy', 'tag' => null]],
            201,
        ));

        Route::post('/multipart-required', static function (Request $request) {
            if ($request->header('X-Gesso-Mutate-Request') === 'add-parameter') {
                $request->merge(['controller_only' => 'not-on-the-wire']);
            }

            if ($request->header('X-Gesso-Mutate-Request') === 'remove-files') {
                $request->files->replace([]);
            }

            return response()->noContent();
        });
        Route::post('/form-required', static fn() => response()->noContent());
        Route::post('/multipart-encoded', static fn() => response()->noContent());

        // Bearer-protected endpoint in the spec. Route implementation is
        // auth-free in the test app — the library validates against the
        // *spec*'s security declaration, not Laravel's actual middleware.
        Route::get('/v1/secure/bearer', static fn() => response()->json(null));

        Route::get('/filter', static fn() => response()->noContent());
        Route::get('/cookie/form/explode/string', static fn() => response(''));
        Route::patch('/v1/pets/{petId}', static fn() => response()->json(
            ['data' => ['id' => 42, 'name' => 'Buddy', 'tag' => null]],
        ));
    }
}
