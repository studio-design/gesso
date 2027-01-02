<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const JSON_THROW_ON_ERROR;

use Illuminate\Http\Response as LaravelResponse;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\BodyBoundaryCases;
use Studio\Gesso\Tests\Helpers\CreatesTestResponse;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

use function explode;
use function json_encode;

require_once __DIR__ . '/../Helpers/LaravelConfigMock.php';

class ValidatesOpenApiSchemaTest extends TestCase
{
    use CreatesTestResponse;
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function empty_body_204_response_passes_validation(): void
    {
        $response = $this->makeTestResponse('', 204);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::DELETE,
            '/v1/pets/123',
        );
    }

    #[Test]
    public function empty_body_200_without_content_schema_passes_validation(): void
    {
        $response = $this->makeTestResponse('', 200);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/health',
        );
    }

    #[Test]
    public function json_body_response_passes_validation(): void
    {
        $body = (string) json_encode(
            ['data' => [['id' => 1, 'name' => 'Fido', 'tag' => null]]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function invalid_json_body_fails_validation(): void
    {
        $body = (string) json_encode(['wrong_key' => 'value'], JSON_THROW_ON_ERROR);
        $response = $this->makeTestResponse($body, 200);

        $this->expectException(AssertionFailedError::class);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function empty_body_fails_when_spec_requires_json_schema(): void
    {
        $response = $this->makeTestResponse('', 200);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Response body is empty');

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function validation_failure_message_includes_a_curl_reproduction(): void
    {
        $body = (string) json_encode(['wrong_key' => 'value'], JSON_THROW_ON_ERROR);
        $response = $this->makeTestResponse($body, 200);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("Reproduce: curl -X GET '/v1/pets'", $e->getMessage());
        }
    }

    #[Test]
    public function validation_failure_message_includes_spec_name(): void
    {
        $body = (string) json_encode(['wrong_key' => 'value'], JSON_THROW_ON_ERROR);
        $response = $this->makeTestResponse($body, 200);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('spec: petstore-3.0');

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function successful_validation_records_coverage(): void
    {
        $body = (string) json_encode(
            ['data' => [['id' => 1, 'name' => 'Fido']]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('petstore-3.0', $covered);
        $this->assertArrayHasKey('GET /v1/pets', $covered['petstore-3.0']);
    }

    #[Test]
    public function literal_null_response_body_is_type_checked(): void
    {
        // Issue #246: a response body of the literal JSON `null` is
        // type-checked against the schema instead of being read as an absent
        // body. GET /v1/pets declares a `type: object` 200 schema, so a null
        // body fails with a schema type error. Before the fix the Laravel
        // adapter decoded through TestResponse::json(), whose "null decode ==
        // invalid JSON" heuristic raised a misleading framework failure.
        $response = $this->makeTestResponse('null', 200);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('must match the type');

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function literal_null_response_body_with_json_content_type_is_type_checked(): void
    {
        // Issue #246: the literal-null fix applies on the explicit-Content-Type
        // path too, not only when the header is absent. A response with
        // `Content-Type: application/json` and a `null` body is type-checked
        // against GET /v1/pets' `type: object` 200 schema and fails.
        $response = $this->makeTestResponse('null', 200, ['Content-Type' => 'application/json']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('must match the type');

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function scalar_response_body_is_type_checked(): void
    {
        // Issue #246: a scalar JSON body (the integer `123`) reaches the
        // validator and is type-checked. Before the fix the body extractor's
        // `?array` return type raised a TypeError on a non-array decoded
        // body; the Laravel and Symfony adapters now behave identically.
        $response = $this->makeTestResponse('123', 200);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('must match the type');

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function non_json_html_body_passes_as_null_body(): void
    {
        $response = $this->makeTestResponse(
            '<html><body>Done</body></html>',
            204,
            ['Content-Type' => 'text/html'],
        );

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::DELETE,
            '/v1/pets/123',
        );
    }

    #[Test]
    public function non_json_body_fails_with_content_type_mismatch(): void
    {
        $response = $this->makeTestResponse(
            '<html><body>OK</body></html>',
            200,
            ['Content-Type' => 'text/html'],
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("Response Content-Type 'text/html' is not defined for");

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function json_content_type_response_still_validates(): void
    {
        $body = (string) json_encode(
            ['data' => [['id' => 1, 'name' => 'Buddy', 'tag' => 'dog']]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200, ['Content-Type' => 'application/json']);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function json_content_type_with_charset_validates(): void
    {
        $body = (string) json_encode(
            ['data' => [['id' => 1, 'name' => 'Buddy', 'tag' => 'dog']]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200, ['Content-Type' => 'application/json; charset=utf-8']);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function an_undeclared_vendor_json_content_type_fails(): void
    {
        $body = (string) json_encode(
            ['data' => [['id' => 1, 'name' => 'Buddy', 'tag' => 'dog']]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200, ['Content-Type' => 'application/vnd.api+json']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("[GSO205] Response Content-Type 'application/vnd.api+json' is not defined");

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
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
        $response = $this->makeTestResponse(
            'not json at all',
            200,
            ['Content-Type' => 'application/jsonsomethingweird'],
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage(
            "Response Content-Type 'application/jsonsomethingweird' is not defined",
        );

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function missing_content_type_header_still_parses_json(): void
    {
        $body = (string) json_encode(
            ['data' => [['id' => 1, 'name' => 'Rex', 'tag' => 'dog']]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    public function json_content_type_in_spec_with_mixed_content_types_validates_schema(): void
    {
        $body = (string) json_encode(['error' => 'Pet already exists'], JSON_THROW_ON_ERROR);
        $response = $this->makeTestResponse($body, 409, ['Content-Type' => 'application/json']);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::POST,
            '/v1/pets',
        );
    }

    #[Test]
    public function non_json_content_type_in_spec_with_mixed_content_types_passes(): void
    {
        $response = $this->makeTestResponse(
            '<html><body>Conflict</body></html>',
            409,
            ['Content-Type' => 'text/html'],
        );

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::POST,
            '/v1/pets',
        );
    }

    #[Test]
    #[OpenApiSpec('nested-empty-object')]
    public function nested_empty_object_round_trips_through_request_and_response(): void
    {
        // Issue #559: json_decode(..., false) on both the Laravel request
        // (extractRequestBody()) and response (extractJsonBody()) decode
        // paths so a nested `{}` reaches opis as an empty object, not `[]`
        // flattened by assoc decoding.
        $request = Request::create(
            '/echo',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"reasoning":{}}',
        );

        $this->runOpenApiRequestAssertion($request, null, HttpMethod::POST, '/echo');

        $response = $this->makeTestResponse('{"reasoning":{}}', 200);

        $this->assertOpenApiResponse($response, HttpMethod::POST, '/echo');
    }

    #[Test]
    #[OpenApiSpec('body-boundaries')]
    #[DataProviderExternal(BodyBoundaryCases::class, 'json')]
    public function request_preserves_wire_body_boundaries(string $path, string $wire, bool $valid): void
    {
        $request = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $wire);
        if (!$valid) {
            $this->expectException(AssertionFailedError::class);
        }
        $this->runOpenApiRequestAssertion($request, null, HttpMethod::POST, $path);
    }

    #[Test]
    #[OpenApiSpec('body-boundaries')]
    #[DataProviderExternal(BodyBoundaryCases::class, 'json')]
    public function response_preserves_wire_body_boundaries(string $path, string $wire, bool $valid): void
    {
        $response = $this->makeTestResponse($wire, 200, ['Content-Type' => 'application/json']);
        if (!$valid) {
            $this->expectException(AssertionFailedError::class);
        }
        $this->assertOpenApiResponse($response, HttpMethod::POST, $path);
    }

    #[Test]
    #[OpenApiSpec('body-boundaries')]
    #[DataProviderExternal(BodyBoundaryCases::class, 'opaque')]
    public function opaque_request_preserves_body_presence(string $wire, bool $valid): void
    {
        $request = Request::create('/opaque', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/xml'], $wire);
        if (!$valid) {
            $this->expectException(AssertionFailedError::class);
        }
        $this->runOpenApiRequestAssertion($request, null, HttpMethod::POST, '/opaque');
    }

    #[Test]
    public function a_500_failure_names_the_application_exception(): void
    {
        $response = $this->makeCrashedResponse(503, new RuntimeException("boom\n  at the database"), reported: true);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith(
                'OpenAPI schema validation failed for GET /v1/pets (spec: petstore-3.0); the application threw RuntimeException: boom at the database at ' . __FILE__ . ':',
                explode("\n", $e->getMessage())[0],
            );
        }
    }

    #[Test]
    public function a_500_failure_names_the_exception_on_the_first_line_in_agent_output(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Agent);
        $response = $this->makeCrashedResponse(503, new RuntimeException('boom'), reported: true);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $lines = explode("\n", $e->getMessage());

            $this->assertStringStartsWith('[GSO203] ', $lines[0]);
            $this->assertStringContainsString('; the application threw RuntimeException: boom at ', $lines[0]);
            $this->assertSame('Context: OpenAPI schema validation failed for GET /v1/pets (spec: petstore-3.0)', $lines[1]);
        } finally {
            ValidationOutput::reset();
        }
    }

    /** Laravel's own assertions print the message of a reported exception only. */
    #[Test]
    public function a_500_failure_omits_the_message_of_an_unreported_exception(): void
    {
        $response = $this->makeCrashedResponse(503, new RuntimeException('secret'), reported: false);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('the application threw RuntimeException at ' . __FILE__ . ':', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    #[Test]
    public function a_failure_below_500_does_not_name_the_exception(): void
    {
        $response = $this->makeCrashedResponse(418, new RuntimeException('boom'), reported: true);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringNotContainsString('the application threw', $e->getMessage());
        }
    }

    protected function openApiSpec(): string
    {
        return 'petstore-3.0';
    }

    /** @return TestResponse<LaravelResponse> */
    private function makeCrashedResponse(int $status, Throwable $exception, bool $reported): TestResponse
    {
        $response = new LaravelResponse('{}', $status, ['Content-Type' => 'application/json']);
        $response->withException($exception);
        $testResponse = new TestResponse($response);

        return $reported ? $testResponse->withExceptions(new Collection([$exception])) : $testResponse;
    }
}
