<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const JSON_THROW_ON_ERROR;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Coverage\EndpointCoverageState;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\CreatesTestResponse;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_column;
use function fopen;
use function json_encode;
use function rewind;
use function stream_get_contents;
use function substr_count;

// Load namespace-level config() mock before the trait resolves the function call.
require_once __DIR__ . '/../Helpers/LaravelConfigMock.php';

/**
 * Issue #741: `laravel.require_skip_reason` and the skip record. The class
 * carries a reason-less attribute; a method attribute overrides it.
 *
 * @phpstan-import-type EndpointSummary from OpenApiCoverageTracker
 */
#[SkipOpenApi]
class ValidatesOpenApiSchemaSkipReasonTest extends TestCase
{
    use CreatesTestResponse;
    use ValidatesOpenApiSchema;

    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        $GLOBALS['__openapi_testing_config'] = [
            'gesso.spec.default' => 'petstore-3.0',
            'gesso.laravel.auto_assert' => true,
        ];
        $stderr = fopen('php://memory', 'w+');
        $this->assertNotFalse($stderr);
        $this->stderr = $stderr;
        Diagnostics::overrideStderrForTesting($this->stderr);
        self::$skipWarningHandler = static function (): void {};
    }

    protected function tearDown(): void
    {
        self::$skipWarningHandler = null;
        Diagnostics::overrideStderrForTesting(null);
        ValidationOutput::reset();
        unset($GLOBALS['__openapi_testing_config']);
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function the_default_is_warn(): void
    {
        $this->dispatchGet('/v1/pets');

        $this->assertStringContainsString(
            '[Gesso] WARNING: [GSO002] ' . self::class . '::the_default_is_warn is marked #[SkipOpenApi] without a reason.',
            $this->stderrOutput(),
        );
    }

    #[Test]
    public function fail_without_a_reason_fails_the_test(): void
    {
        $this->mode('fail');

        try {
            $this->dispatchGet('/v1/pets');
            $this->fail('Expected the missing reason to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith('[GSO002] ' . self::class . '::fail_without_a_reason_fails_the_test is marked #[SkipOpenApi] without a reason.', $e->getMessage());
            $this->assertStringContainsString('(laravel.require_skip_reason = fail)', $e->getMessage());
            $this->assertStringNotContainsString('Explain:', $e->getMessage());
        }
    }

    #[Test]
    #[SkipOpenApi(reason: 'legacy shape')]
    public function fail_with_a_method_reason_passes_over_the_reason_less_class_attribute(): void
    {
        $this->mode('fail');

        $this->dispatchGet('/v1/pets');

        $this->assertSame('', $this->stderrOutput());
    }

    #[Test]
    #[SkipOpenApi(reason: '0')]
    public function zero_is_a_reason(): void
    {
        $this->mode('fail');

        $this->dispatchGet('/v1/pets');

        $this->assertSame([['reason' => '0', 'requests' => 1]], $this->endpoint('GET /v1/pets')['attributeSkips']);
    }

    #[Test]
    #[SkipOpenApi(reason: 'legacy shape')]
    public function a_skip_on_a_path_listed_twice_is_recorded_where_the_method_is_declared(): void
    {
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'identical-paths';

        $this->dispatchGet('/users/ann');

        $endpoints = OpenApiCoverageTracker::current()->computeCoverageOn('identical-paths')['endpoints'];
        $this->assertSame(['DELETE /users/{id}' => 0, 'GET /users/{name}' => 1], array_column($endpoints, 'attributeSkippedRequestCount', 'endpoint'));
    }

    #[Test]
    #[SkipOpenApi(reason: "  \t ")]
    public function a_whitespace_only_reason_is_missing(): void
    {
        $this->mode('fail');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO002]');

        $this->dispatchGet('/v1/pets');
    }

    #[Test]
    public function fail_fires_without_a_spec_name(): void
    {
        $this->mode('fail');
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = '';

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO002]');

        $this->dispatchGet('/v1/pets');
    }

    #[Test]
    public function fail_fires_when_the_spec_cannot_be_loaded(): void
    {
        $this->mode('fail');
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'malformed';

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO002]');

        $this->dispatchGet('/v1/pets');
    }

    #[Test]
    public function warn_prints_once_per_test_and_the_test_passes(): void
    {
        $this->mode('warn');

        $this->dispatchGet('/v1/pets');
        $this->dispatchGet('/v1/pets');

        $this->assertSame(1, substr_count($this->stderrOutput(), '[GSO002]'));
        $this->assertSame([['reason' => null, 'requests' => 2]], $this->endpoint('GET /v1/pets')['attributeSkips']);
    }

    #[Test]
    public function off_is_silent_and_still_records(): void
    {
        $this->mode('off');

        $this->dispatchGet('/v1/pets');

        $this->assertSame('', $this->stderrOutput());
        $this->assertSame(1, $this->endpoint('GET /v1/pets')['attributeSkippedRequestCount']);
    }

    #[Test]
    public function a_request_hook_failure_leaves_no_one_shot_flag_behind(): void
    {
        $this->mode('fail');
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $this->skipResponseCode(500);
        $this->withoutResponseValidation();
        $this->expectInvalidResponse();

        try {
            $this->maybeAutoValidateOpenApiRequest(Request::create('/v1/pets'), HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the missing reason to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('[GSO002]', $e->getMessage());
        }

        $this->assertFalse($this->skipNextResponseValidation);
        $this->assertSame([], $this->skipNextResponseCodes);
        $this->assertFalse($this->expectInvalidNextResponse);
        $this->assertFalse($this->attributeSkipNoted);
    }

    #[Test]
    public function an_invalid_mode_fails_loudly(): void
    {
        $this->mode('maybe');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("gesso.laravel.require_skip_reason must be one of off, warn, fail, got 'maybe'.");

        $this->dispatchGet('/v1/pets');
    }

    #[Test]
    public function a_padded_upper_case_mode_is_accepted(): void
    {
        $this->mode(' FAIL ');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO002]');

        $this->dispatchGet('/v1/pets');
    }

    #[Test]
    public function agent_format_appends_the_explain_line(): void
    {
        $this->mode('fail');
        ValidationOutput::use(ValidationOutputFormat::Agent);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("(laravel.require_skip_reason = fail)\nExplain: vendor/bin/gesso explain GSO002");

        $this->dispatchGet('/v1/pets');
    }

    #[Test]
    public function an_explicit_assertion_is_neither_enforced_nor_recorded(): void
    {
        $this->mode('fail');
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_assert'] = false;

        $this->assertOpenApiResponse($this->validPets(), HttpMethod::GET, '/v1/pets');

        $this->assertSame(0, OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0')['attributeSkippedRequests']);
    }

    #[Test]
    public function a_no_op_attribute_is_neither_enforced_nor_recorded(): void
    {
        $this->mode('fail');
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_assert'] = false;

        $this->dispatchGet('/v1/pets');

        $this->assertSame(0, OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0')['attributeSkippedRequests']);
    }

    #[Test]
    public function a_skip_is_recorded_under_the_path_template(): void
    {
        $this->mode('off');

        $this->dispatchGet('/v1/pets/123');

        $endpoint = $this->endpoint('GET /v1/pets/{petId}');
        $this->assertSame([['reason' => null, 'requests' => 1]], $endpoint['attributeSkips']);
        $this->assertSame(EndpointCoverageState::Uncovered, $endpoint['state']);
    }

    #[Test]
    public function both_hooks_count_one_skip_per_dispatch(): void
    {
        $this->mode('off');
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;

        for ($i = 0; $i < 2; $i++) {
            $this->maybeAutoValidateOpenApiRequest(Request::create('/v1/pets'), HttpMethod::GET, '/v1/pets');
            $this->dispatchGet('/v1/pets');
        }

        $this->assertSame(2, $this->endpoint('GET /v1/pets')['attributeSkippedRequestCount']);
    }

    #[Test]
    public function a_path_the_spec_does_not_declare_goes_to_unmatched(): void
    {
        $this->mode('off');

        $this->dispatchGet('/oauth/callback');

        $result = OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0');
        $this->assertSame([['reason' => null, 'requests' => 1]], $result['unmatchedAttributeSkips']);
        $this->assertSame(1, $result['attributeSkippedRequests']);
    }

    #[Test]
    public function a_skip_is_not_a_coverage_observation(): void
    {
        $this->mode('off');

        $this->dispatchGet('/v1/pets');

        $this->assertSame([], OpenApiCoverageTracker::current()->getCoveredOn());
        $this->assertFalse(OpenApiCoverageTracker::current()->hasAnyCoverageOn('petstore-3.0'));
    }

    #[Test]
    public function an_explicit_assertion_after_a_skip_still_covers_its_response(): void
    {
        $this->mode('off');
        $body = (string) json_encode(['data' => ['id' => 1, 'name' => 'Fido', 'tag' => null]], JSON_THROW_ON_ERROR);
        $response = $this->makeTestResponse($body, 200);

        $this->maybeAutoAssertOpenApiSchema($response, HttpMethod::GET, '/v1/pets/1');
        $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets/1');

        $endpoint = $this->endpoint('GET /v1/pets/{petId}');
        $this->assertSame(1, $endpoint['attributeSkippedRequestCount']);
        $this->assertSame(EndpointCoverageState::Partial, $endpoint['state']);
        $states = [];
        foreach ($endpoint['responses'] as $row) {
            $states[] = $row['statusKey'] . ' ' . $row['state']->value;
        }
        $this->assertContains('200 validated', $states);
        $this->assertContains('404 uncovered', $states);
    }

    #[Test]
    #[SkipOpenApi(reason: 'legacy shape')]
    public function a_path_template_the_matcher_refuses_records_the_skip_as_unmatched(): void
    {
        $this->mode('fail');
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'adjacent-placeholders';

        $this->dispatchGet('/files/report.pdf');

        $this->assertSame(
            [['operation' => null, 'reason' => 'legacy shape', 'requests' => 1]],
            OpenApiCoverageTracker::current()->attributeSkipRowsOn('adjacent-placeholders'),
        );
    }

    #[Test]
    public function a_path_template_the_matcher_refuses_still_reaches_the_reason_check(): void
    {
        $this->mode('fail');
        $GLOBALS['__openapi_testing_config']['gesso.spec.default'] = 'adjacent-placeholders';

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[GSO002]');

        $this->dispatchGet('/files/report.pdf');
    }

    #[Test]
    public function an_invalid_mode_in_the_request_hook_leaves_no_one_shot_flag_behind(): void
    {
        $this->mode('maybe');
        $GLOBALS['__openapi_testing_config']['gesso.laravel.auto_validate_request'] = true;
        $this->skipResponseCode(500);
        $this->withoutResponseValidation();
        $this->expectInvalidResponse();

        try {
            $this->maybeAutoValidateOpenApiRequest(Request::create('/v1/pets'), HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the invalid mode to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('must be one of off, warn, fail', $e->getMessage());
        }

        $this->assertFalse($this->skipNextResponseValidation);
        $this->assertSame([], $this->skipNextResponseCodes);
        $this->assertFalse($this->expectInvalidNextResponse);
        $this->assertFalse($this->attributeSkipNoted);
    }

    private function mode(string $mode): void
    {
        $GLOBALS['__openapi_testing_config']['gesso.laravel.require_skip_reason'] = $mode;
    }

    private function dispatchGet(string $path): void
    {
        $this->maybeAutoAssertOpenApiSchema($this->validPets(), HttpMethod::GET, $path);
    }

    /** @return TestResponse<Response> */
    private function validPets(): TestResponse
    {
        $body = (string) json_encode(['data' => [['id' => 1, 'name' => 'Fido', 'tag' => null]]], JSON_THROW_ON_ERROR);

        return $this->makeTestResponse($body, 200);
    }

    /**
     * @return EndpointSummary
     */
    private function endpoint(string $key): array
    {
        foreach (OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0')['endpoints'] as $endpoint) {
            if ($endpoint['endpoint'] === $key) {
                return $endpoint;
            }
        }
        $this->fail("{$key} not in the spec");
    }

    private function stderrOutput(): string
    {
        rewind($this->stderr);

        return (string) stream_get_contents($this->stderr);
    }
}
