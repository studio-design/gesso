<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Symfony\Component\HttpFoundation\Request;

use function explode;
use function json_encode;

// Load namespace-level config() mock before the trait resolves the function call.
require_once __DIR__ . '/../Helpers/LaravelConfigMock.php';

/**
 * Covers the request-side auto-validation hook introduced by issue #69. The
 * hook mirrors {@see ValidatesOpenApiSchema::maybeAutoAssertOpenApiSchema()}
 * for requests: same per-request flag consumption, same #[SkipOpenApi]
 * opt-out, same config-driven on/off.
 *
 * End-to-end integration through Laravel's HTTP helpers lives in
 * AutoValidateRequestIntegrationTest. These unit tests drive the hook
 * directly so failure modes can be pinned without a full Testbench app.
 */
class ValidatesOpenApiSchemaAutoValidateRequestTest extends TestCase
{
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        $GLOBALS['__openapi_testing_config'] = [
            'gesso.spec.default' => 'petstore-3.0',
            // Bare #[SkipOpenApi] here is the subject, not a missing reason (issue #741).
            'gesso.laravel.require_skip_reason' => 'off',
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__openapi_testing_config']);
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function auto_validate_request_true_passes_valid_post_body(): void
    {
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['name' => 'Fido']);

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');

        // Valid request records coverage under the matched path.
        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('petstore-3.0', $covered);
        $this->assertArrayHasKey('POST /v1/pets', $covered['petstore-3.0']);
    }

    #[Test]
    public function request_side_records_as_validated_not_skipped_only(): void
    {
        // Guards the default-arg contract at the trait level: a future
        // refactor that forwards `!isSkipped()` from a request result (or
        // adds a request-side skip concept) would silently flip every
        // request-only endpoint to skipped-only without this assertion.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['name' => 'Fido']);

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');

        // Request-side recording uses recordRequestOn() so the endpoint is
        // marked request-only — request validation has no response context to
        // mark response-level coverage. This is by design (#111): only the
        // response hook records (status, content-type) granularity.
        $coverage = OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0');
        $endpoint = null;
        foreach ($coverage['endpoints'] as $summary) {
            if ($summary['endpoint'] === 'POST /v1/pets') {
                $endpoint = $summary;

                break;
            }
        }
        $this->assertNotNull($endpoint);
        $this->assertTrue($endpoint['requestReached']);
        $this->assertSame(EndpointCoverageState::RequestOnly, $endpoint['state']);
        $this->assertSame(0, $endpoint['skippedResponseCount']);
    }

    #[Test]
    public function auto_validate_request_true_raises_on_invalid_body(): void
    {
        // /v1/pets POST requires `name` per the spec. Sending a body without
        // it is the canonical request-side contract drift.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['not_name' => 'x']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
    }

    #[Test]
    public function auto_validate_request_type_checks_literal_null_body(): void
    {
        // Issue #246: a request body of the literal JSON `null` with no
        // Content-Type is type-checked against the requestBody schema instead
        // of being read as an absent body. POST /v1/pets requires a
        // `type: object` body, so a null body fails loudly with a schema type
        // error — before the fix the decoded `null` was misreported as an
        // empty body.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = Request::create('/v1/pets', 'POST', [], [], [], [], 'null');
        $request->headers->remove('Content-Type');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('must match the type');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
    }

    #[Test]
    public function auto_validate_request_true_raises_on_missing_bearer(): void
    {
        // Without auto-inject, a bearer-protected endpoint called without any
        // Authorization header must fail request validation — proves that the
        // security-side of the validator is wired through.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = Request::create('/v1/secure/bearer', 'GET');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Authorization header is missing');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::GET, '/v1/secure/bearer');
    }

    #[Test]
    public function auto_validate_request_false_does_not_validate(): void
    {
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = false;

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['not_name' => 'x']);

        // No exception even though the body is invalid.
        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function auto_validate_request_not_set_defaults_to_skip(): void
    {
        $request = $this->makeJsonRequest('POST', '/v1/pets', ['not_name' => 'x']);

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function without_request_validation_skips_next_call(): void
    {
        // Flag must actually suppress validation now that the hook is live —
        // previously this was forward-looking and had no observable effect.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['not_name' => 'x']);

        $this->withoutRequestValidation();
        // Does not throw despite invalid body.
        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function without_request_validation_flag_resets_after_one_call(): void
    {
        // Core guarantee from #41 — same semantics apply to the request side.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $invalidRequest = $this->makeJsonRequest('POST', '/v1/pets', ['not_name' => 'x']);

        $this->withoutRequestValidation();
        $this->maybeAutoValidateOpenApiRequest($invalidRequest, HttpMethod::POST, '/v1/pets');

        // Second identical call must re-validate.
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->maybeAutoValidateOpenApiRequest($invalidRequest, HttpMethod::POST, '/v1/pets');
    }

    #[Test]
    public function skip_flag_consumed_even_when_auto_validate_request_disabled(): void
    {
        // Flag tracks the HTTP call boundary; consumption must happen whether
        // or not validation ran. Otherwise, flipping auto_validate_request
        // from off → on mid-test would silently apply the stale flag.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = false;

        $this->withoutRequestValidation();
        $this->maybeAutoValidateOpenApiRequest(
            $this->makeJsonRequest('POST', '/v1/pets', ['name' => 'ok']),
            HttpMethod::POST,
            '/v1/pets',
        );

        // Re-enable and send an invalid body — must throw, proving the flag
        // did not carry over from the previous (config-disabled) call.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $this->expectException(AssertionFailedError::class);
        $this->maybeAutoValidateOpenApiRequest(
            $this->makeJsonRequest('POST', '/v1/pets', ['not_name' => 'x']),
            HttpMethod::POST,
            '/v1/pets',
        );
    }

    #[Test]
    #[SkipOpenApi(reason: 'intentional contract violation')]
    public function skip_open_api_attribute_opts_method_out_of_request_validation(): void
    {
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['not_name' => 'x']);

        // Does not throw, does not record coverage — parallels attribute
        // behavior on the response side.
        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function null_request_is_noop(): void
    {
        // Defensive: createTestResponse receives a nullable $request from
        // Laravel. If null is ever passed through, the hook must not crash.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $this->maybeAutoValidateOpenApiRequest(null, null, null);

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function null_method_is_noop(): void
    {
        // HttpMethod::tryFrom() returns null for unrecognized verbs (e.g. a
        // hypothetical LINK / UNLINK). The hook must not try to validate.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['name' => 'ok']);

        $this->maybeAutoValidateOpenApiRequest($request, null, '/v1/pets');

        $this->assertArrayNotHasKey('petstore-3.0', OpenApiCoverageTracker::current()->getCoveredOn());
    }

    #[Test]
    public function auto_validate_request_accepts_truthy_string(): void
    {
        // `'auto_validate_request' => env('X')` is the idiomatic Laravel path
        // and yields "true" (string) — must be coerced just like auto_assert.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = 'true';

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['name' => 'ok']);

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');

        $this->assertArrayHasKey('POST /v1/pets', OpenApiCoverageTracker::current()->getCoveredOn()['petstore-3.0'] ?? []);
    }

    #[Test]
    public function auto_validate_request_with_non_bool_value_fails_loudly(): void
    {
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = 'yolo';

        $request = $this->makeJsonRequest('POST', '/v1/pets', ['name' => 'ok']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('auto_validate_request must be a boolean');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
    }

    #[Test]
    public function unmatched_path_fails_validation(): void
    {
        // OpenApiRequestValidator itself produces the "No matching path" error;
        // this test pins that the trait surfaces it as an assertion failure
        // rather than swallowing it.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = $this->makeJsonRequest('POST', '/does/not/exist', ['name' => 'ok']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No matching path');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/does/not/exist');
    }

    #[Test]
    public function empty_spec_name_fails_loudly_on_request_side(): void
    {
        // Mirrors the response-side guard: returning `''` from openApiSpec()
        // is the misconfigured-defaults case. The trait must shout with an
        // actionable hint rather than silently skipping validation.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = '';

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('openApiSpec() must return a non-empty spec name');

        $this->maybeAutoValidateOpenApiRequest(
            $this->makeJsonRequest('POST', '/v1/pets', ['name' => 'ok']),
            HttpMethod::POST,
            '/v1/pets',
        );
    }

    #[Test]
    public function malformed_json_body_with_content_type_fails_with_clear_message(): void
    {
        // json_decode with JSON_THROW_ON_ERROR raises JsonException on broken
        // bodies; the trait converts it to a PHPUnit failure so the test
        // author sees what happened instead of a mid-stack exception.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = Request::create(
            '/v1/pets',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{not valid json',
        );

        try {
            $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
        } catch (AssertionFailedError $e) {
            $this->assertSame(
                "OpenAPI request validation failed for POST /v1/pets (spec: petstore-3.0):\n"
                . "[GSO116] Request body could not be parsed as JSON: Syntax error\n"
                . "Reproduce: curl -X POST 'http://localhost/v1/pets'",
                explode(' -H ', $e->getMessage())[0],
            );

            return;
        }
        $this->fail('Expected the malformed request body to fail.');
    }

    #[Test]
    public function request_failure_includes_a_redacted_curl_reproduction(): void
    {
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = Request::create(
            '/v1/pets',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer real-token'],
            '{}',
        );

        try {
            $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
            $this->fail('Expected the request assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Reproduce: curl -X POST', $e->getMessage());
            $this->assertStringContainsString("--data '{}'", $e->getMessage());
            $this->assertStringContainsString(': <redacted>', $e->getMessage());
            $this->assertStringNotContainsString('real-token', $e->getMessage());
        }
    }

    #[Test]
    public function request_failure_curl_includes_cookies_as_a_redacted_header(): void
    {
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = Request::create(
            '/v1/pets',
            'POST',
            [],
            ['session' => 'secret-session'],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{}',
        );

        try {
            $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
            $this->fail('Expected the request assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("-H 'cookie: <redacted>'", $e->getMessage());
            $this->assertStringNotContainsString('secret-session', $e->getMessage());
        }
    }

    #[Test]
    public function malformed_json_body_without_content_type_adds_hint(): void
    {
        // Missing Content-Type on a non-empty body falls through to the JSON
        // decode path (documented lenient behavior). If it fails, the error
        // message appends a hint that the header was absent so the user
        // knows to set it. Symfony's Request::create auto-sets Content-Type
        // to x-www-form-urlencoded when a body is provided, so we explicitly
        // clear it to reach the "empty Content-Type" branch of extractRequestBody().
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = Request::create('/v1/pets', 'POST', [], [], [], [], '{not valid json');
        $request->headers->remove('Content-Type');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('no Content-Type header was present on the request');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
    }

    #[Test]
    public function content_type_containing_json_substring_is_not_decoded_as_json(): void
    {
        // Issue #251: a Content-Type that merely contains the substring "json"
        // (e.g. application/jsonsomethingweird) is NOT a JSON media type. The
        // adapter defers to ContentTypeMatcher::isJsonContentType() — the same
        // strict check the validator uses — so a non-JSON body is left
        // undecoded and the validator surfaces its clean "Content-Type is not
        // defined" diagnostic instead of a misleading "could not be parsed as
        // JSON" parse error.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = Request::create(
            '/v1/pets',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/jsonsomethingweird'],
            'not json at all',
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage(
            "Request Content-Type 'application/jsonsomethingweird' is not defined",
        );

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
    }

    #[Test]
    public function non_json_content_type_body_is_treated_as_null(): void
    {
        // Regression guard: a form-urlencoded body must not be handed to the
        // validator as raw content — it returns `null` so the validator's
        // body-schema check runs against "no JSON body" and surfaces the
        // right error rather than a coercion one.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        $request = Request::create(
            '/v1/pets',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            'name=fido',
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/v1/pets');
    }

    // ========================================
    // Issue #179: skip_request_validation_response_codes
    // ========================================

    #[Test]
    public function invalid_request_with_documented_4xx_response_is_skipped_not_failed(): void
    {
        // The end-to-end goal of #179: an invalid POST body that yields a
        // documented 422 must not surface as a request-validation failure
        // when auto_validate_request is on with the default 422/400 skip set.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'request-validation-skip';

        $request = $this->makeJsonRequest('POST', '/exact-422', []); // missing required `name`

        // Must NOT throw — the documented 422 response downgrades the failure.
        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/exact-422', 422);

        // Coverage still records the endpoint as touched on the request side.
        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('request-validation-skip', $covered);
        $this->assertArrayHasKey('POST /exact-422', $covered['request-validation-skip']);
    }

    #[Test]
    public function invalid_request_with_undocumented_4xx_response_still_fails(): void
    {
        // /no-4xx documents only 200/500. A 422 there is a spec gap, and the
        // downgrade must NOT swallow it — the test author needs to see that
        // their impl is returning a status the spec never declared.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'request-validation-skip';

        $request = $this->makeJsonRequest('POST', '/no-4xx', []);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/no-4xx', 422);
    }

    #[Test]
    public function downgrade_off_when_skip_request_validation_response_codes_empty(): void
    {
        // Opt-out: empty array disables the feature so strict request-side
        // validation is preserved.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'request-validation-skip';
        $GLOBALS['__openapi_testing_config']['gesso.validation.skip_request_validation_response_codes'] = [];

        $request = $this->makeJsonRequest('POST', '/exact-422', []);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/exact-422', 422);
    }

    #[Test]
    public function two_hundred_response_does_not_trigger_downgrade(): void
    {
        // Common bug shape this guards against: a 200-expected test starts
        // returning 200 for an invalid body (impl missed the validation).
        // The downgrade must NOT fire on 200; the failure must still fail.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'request-validation-skip';

        $request = $this->makeJsonRequest('POST', '/exact-422', []);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/exact-422', 200);
    }

    #[Test]
    public function records_request_skip_reason_in_coverage_for_downgraded_failure(): void
    {
        // Issue #179 ゴール: coverage records "request validation skipped due
        // to documented 4xx response" so the spec-coverage report still
        // reflects that the endpoint was exercised, but with a skip reason
        // attached rather than a clean validated state.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'request-validation-skip';

        $request = $this->makeJsonRequest('POST', '/exact-422', []);
        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/exact-422', 422);

        $state = OpenApiCoverageTracker::current()->exportStateOn();
        $endpoint = $state['specs']['request-validation-skip']['POST /exact-422'] ?? null;
        $this->assertNotNull($endpoint);
        $this->assertTrue($endpoint['requestReached']);
        $this->assertArrayHasKey('requestSkipReason', $endpoint);
        $this->assertNotNull($endpoint['requestSkipReason']);
        $this->assertStringContainsString('422', (string) $endpoint['requestSkipReason']);
    }

    #[Test]
    public function records_request_skip_reason_in_coverage_for_non_json_schema_body(): void
    {
        // Issue #254 end-to-end: a non-JSON request Content-Type that matched
        // a spec media-type key declaring a `schema` is downgraded to Skipped
        // by the request validator. The trait must forward that skip reason
        // into coverage so the endpoint is recorded as request-reached with a
        // skip reason rather than a clean validated request.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'non-json-content-schema';

        $request = Request::create(
            '/text-with-schema',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            'plain body',
        );

        // text/plain with a schema → Skipped, not a failure: no exception.
        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/text-with-schema');

        $state = OpenApiCoverageTracker::current()->exportStateOn();
        $endpoint = $state['specs']['non-json-content-schema']['POST /text-with-schema'] ?? null;
        $this->assertNotNull($endpoint);
        $this->assertTrue($endpoint['requestReached']);
        $this->assertArrayHasKey('requestSkipReason', $endpoint);
        $this->assertNotNull($endpoint['requestSkipReason']);
        $this->assertStringContainsString(
            'JSON Schema engine only',
            (string) $endpoint['requestSkipReason'],
        );
    }

    #[Test]
    public function request_validator_reads_skip_codes_config_per_test_case(): void
    {
        // The validator is cached per TestCase instance (#554). A config
        // change made after one test case built its validator must still
        // reach the next test case, which PHPUnit constructs fresh.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'request-validation-skip';

        // First call: default ['422', '400'] — invalid body + documented 422
        // response is downgraded silently (no exception).
        $request = $this->makeJsonRequest('POST', '/exact-422', []);
        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/exact-422', 422);

        // Strict mode for the next test case: its validator is built with the
        // new (empty) skip set, so the call fails loud.
        $GLOBALS['__openapi_testing_config']['gesso.validation.skip_request_validation_response_codes'] = [];
        $other = new self($this->name());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        $other->maybeAutoValidateOpenApiRequest(
            $this->makeJsonRequest('POST', '/exact-422', []),
            HttpMethod::POST,
            '/exact-422',
            422,
        );
    }

    #[Test]
    public function backward_compat_call_without_response_status_still_works(): void
    {
        // Direct callers (test harnesses, framework adapters not yet
        // forwarding response status) keep working — the trait method's new
        // 4th arg is optional and defaults to null, so the old 3-arg shape
        // continues to validate without downgrade.
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'request-validation-skip';

        $request = $this->makeJsonRequest('POST', '/exact-422', []);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed');

        // 3-arg call (no responseStatusCode) — must behave exactly like before #179.
        $this->maybeAutoValidateOpenApiRequest($request, HttpMethod::POST, '/exact-422');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function makeJsonRequest(string $method, string $path, array $body): Request
    {
        return Request::create(
            $path,
            $method,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode($body, JSON_THROW_ON_ERROR),
        );
    }
}
