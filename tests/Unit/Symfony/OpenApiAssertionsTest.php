<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Symfony;

use const JSON_THROW_ON_ERROR;
use const UPLOAD_ERR_INI_SIZE;
use const UPLOAD_ERR_OK;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Symfony\OpenApiAssertions;
use Studio\Gesso\Tests\Helpers\BodyBoundaryCases;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelBrowser;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function base64_encode;
use function explode;
use function fclose;
use function fopen;
use function fseek;
use function ftell;
use function fwrite;
use function json_decode;
use function str_repeat;

#[OpenApiSpec('petstore-3.0')]
final class OpenApiAssertionsTest extends TestCase
{
    use OpenApiAssertions;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function valid_response_passes_validation(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new JsonResponse(['data' => [['id' => 1, 'name' => 'Fido', 'tag' => null]]]);

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function a_response_validates_against_a_method_and_path_without_a_request(): void
    {
        $this->assertOpenApiResponse(new JsonResponse(['data' => [['id' => 1, 'name' => 'Fido', 'tag' => null]]]), method: 'GET', path: '/v1/pets');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed for GET /v1/pets');

        $this->assertOpenApiResponse(new JsonResponse(['wrong_key' => 'value']), method: 'GET', path: '/v1/pets');
    }

    #[Test]
    #[OpenApiSpec('item-schema-streams-3.2')]
    public function a_buffered_stream_response_with_a_bad_item_fails_and_names_it(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[/1]');

        $this->assertOpenApiResponse(
            new Response("event: a\ndata: x\n\ndata: y\n\n", 200, ['Content-Type' => 'text/event-stream']),
            method: 'GET',
            path: '/events',
        );
    }

    #[Test]
    public function a_response_validates_against_a_lowercase_method_and_a_path_template(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI schema validation failed for GET /v1/pets/{petId}');

        $this->assertOpenApiResponse(new JsonResponse(['wrong_key' => 'value']), method: 'get', path: '/v1/pets/{petId}');
    }

    #[Test]
    public function a_response_without_a_request_or_method_and_path_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('assertOpenApiResponse() needs the request, or both method: and path:.');

        $this->assertOpenApiResponse(new JsonResponse([]), method: 'GET');
    }

    #[Test]
    #[OpenApiSpec('body-boundaries')]
    public function documented_raw_browser_request_preserves_an_empty_object(): void
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response($request->getContent(), 200, ['Content-Type' => 'application/json']);
            }
        };
        $client = new HttpKernelBrowser($kernel);
        $client->request('POST', '/object', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        $this->assertOpenApiExchange($client);

        $client->jsonRequest('POST', '/object', []);
        $this->expectException(AssertionFailedError::class);
        $this->assertOpenApiExchange($client);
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
        $this->assertOpenApiRequest($request);
    }

    #[Test]
    #[OpenApiSpec('body-boundaries')]
    #[DataProviderExternal(BodyBoundaryCases::class, 'json')]
    public function response_preserves_wire_body_boundaries(string $path, string $wire, bool $valid): void
    {
        $request = Request::create($path, 'POST');
        $response = new Response($wire, 200, ['Content-Type' => 'application/json']);
        if (!$valid) {
            $this->expectException(AssertionFailedError::class);
        }
        $this->assertOpenApiResponse($response, $request);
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
        $this->assertOpenApiRequest($request);
    }

    #[Test]
    #[OpenApiSpec('openapi-3.2')]
    public function openapi_32_plain_operation_works_through_symfony_adapter(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new JsonResponse(['data' => [['id' => 1, 'name' => 'Fido']]]);

        $this->assertOpenApiResponse($response, $request);

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('GET /v1/pets', $covered['openapi-3.2'] ?? []);
    }

    #[Test]
    #[OpenApiSpec('unsupported-version')]
    public function unsupported_openapi_version_fails_before_response_assertion(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new Response('', 200);

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage("Unsupported OpenAPI version: '3.3.0' (string)");

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function invalid_response_fails_validation(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new JsonResponse(['wrong_key' => 'value']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('spec: petstore-3.0');

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function empty_204_response_passes_validation(): void
    {
        $request = Request::create('/v1/pets/123', 'DELETE');
        $response = new Response('', 204);

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function skipped_5xx_response_passes_validation(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new JsonResponse(['anything' => true], 500);

        // 5xx matches the default skip pattern: body validation is skipped and
        // the result stays valid even though the body is off-schema.
        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function extra_skip_response_code_skips_body_validation(): void
    {
        $request = Request::create('/v1/pets', 'POST');
        $response = new JsonResponse(['wrong_key' => 'value'], 409);

        $this->assertOpenApiResponse($response, $request, extraSkipResponseCodes: ['409']);
    }

    #[Test]
    public function successful_validation_records_response_coverage(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new JsonResponse(['data' => [['id' => 1, 'name' => 'Fido']]]);

        $this->assertOpenApiResponse($response, $request);

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('petstore-3.0', $covered);
        $this->assertArrayHasKey('GET /v1/pets', $covered['petstore-3.0']);
    }

    #[Test]
    public function valid_request_passes_validation(): void
    {
        $request = Request::create('/v1/pets', 'GET');

        $this->assertOpenApiRequest($request);
    }

    #[Test]
    #[OpenApiSpec('psr7')]
    public function non_exploded_query_array_splits_before_percent_decoding(): void
    {
        // Logical value ["owner,admin", "member"]: Request::create() keeps the
        // URI's raw query in QUERY_STRING, so the %2C inside the first element
        // stays distinguishable from the literal delimiter commas.
        $request = Request::create('/filter?role=owner%2Cadmin,member', 'GET');

        $this->assertOpenApiRequest($request);
    }

    #[Test]
    #[OpenApiSpec('non-json-content-schema')]
    public function form_request_body_is_validated_against_its_schema(): void
    {
        // Issue #405: HttpFoundation keeps the parsed form values in the
        // request bag, which is what the schema is applied to.
        $valid = Request::create(
            '/form-required',
            'POST',
            ['name' => 'Fido', 'age' => '3'],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        );

        $this->assertOpenApiRequest($valid);

        $invalid = Request::create(
            '/form-required',
            'POST',
            ['name' => 'Fido', 'age' => 'three'],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('/age');

        $this->assertOpenApiRequest($invalid);
    }

    #[Test]
    #[OpenApiSpec('non-json-content-schema')]
    public function a_failed_upload_does_not_satisfy_a_required_file_part(): void
    {
        // HttpFoundation keeps a failed upload in the files bag with its error
        // code; mapping it onto a part would let a file the server never
        // received satisfy `required`.
        $request = Request::create(
            '/multipart-encoded',
            'POST',
            [],
            [],
            ['avatar' => new UploadedFile(__FILE__, 'avatar.png', 'image/png', UPLOAD_ERR_INI_SIZE, true)],
            ['CONTENT_TYPE' => 'multipart/form-data'],
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('avatar');

        $this->assertOpenApiRequest($request);
    }

    #[Test]
    #[OpenApiSpec('non-json-content-schema')]
    public function dropping_a_failed_upload_keeps_the_remaining_files_a_list(): void
    {
        $request = Request::create(
            '/multipart-file-list',
            'POST',
            [],
            [],
            [
                'files' => [
                    new UploadedFile(__FILE__, 'too-big.png', 'image/png', UPLOAD_ERR_INI_SIZE, true),
                    new UploadedFile(__FILE__, 'ok.png', 'image/png', UPLOAD_ERR_OK, true),
                ],
            ],
            ['CONTENT_TYPE' => 'multipart/form-data'],
        );

        $this->assertOpenApiRequest($request);
    }

    #[Test]
    public function invalid_request_body_fails_validation(): void
    {
        $request = Request::create(
            '/v1/pets',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{}',
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed for POST /v1/pets');

        $this->assertOpenApiRequest($request);
    }

    #[Test]
    public function request_failure_includes_a_redacted_curl_reproduction(): void
    {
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
            $this->assertOpenApiRequest($request);
            $this->fail('Expected the request assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Reproduce: curl -X POST', $e->getMessage());
            $this->assertStringContainsString("--data '{}'", $e->getMessage());
            $this->assertStringContainsString(': <redacted>', $e->getMessage());
            $this->assertStringNotContainsString('real-token', $e->getMessage());
        }
    }

    #[Test]
    public function request_failure_reproduction_omits_decoded_basic_auth_credentials(): void
    {
        $request = Request::create(
            '/v1/pets',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('svc:hunter2')],
            '{}',
        );

        try {
            $this->assertOpenApiRequest($request);
            $this->fail('Expected the request assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("-H 'authorization: <redacted>'", $e->getMessage());
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
            $this->assertStringNotContainsString('php-auth', $e->getMessage());
        }
    }

    #[Test]
    public function a_resource_body_is_bounded_and_restored_when_reporting_a_bad_response(): void
    {
        $stream = fopen('php://temp', 'w+');
        $this->assertIsResource($stream);
        fwrite($stream, str_repeat('x', 1048576));
        fseek($stream, 7);
        $request = Request::create('/v1/pets', 'GET', server: ['CONTENT_TYPE' => 'application/json'], content: $stream);

        try {
            $this->assertOpenApiResponse(new JsonResponse(['unexpected' => 'shape']), $request);
            $this->fail('Expected an invalid response.');
        } catch (AssertionFailedError $e) {
            $this->assertSame(7, ftell($stream));
            $this->assertStringContainsString('Reproduce: [omitted', $e->getMessage());
            $this->assertStringNotContainsString('curl -X', $e->getMessage());
        } finally {
            fclose($stream);
        }
    }

    #[Test]
    public function response_failure_includes_a_curl_reproduction(): void
    {
        $request = Request::create('/v1/pets', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer real-token']);
        $response = new JsonResponse(['unexpected' => 'shape']);

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Reproduce: curl -X GET', $e->getMessage());
            $this->assertStringContainsString('/v1/pets', $e->getMessage());
            $this->assertStringContainsString(': <redacted>', $e->getMessage());
            $this->assertStringNotContainsString('real-token', $e->getMessage());
        }
    }

    #[OpenApiSpec('cookie-parameter-styles')]
    #[Test]
    public function validates_cookie_parameters_from_the_cookie_bag(): void
    {
        $this->assertOpenApiRequest(Request::create('/cookie/form/explode/string', cookies: ['color' => 'blue']));

        foreach ([[], ['color' => 'red']] as $cookies) {
            try {
                $this->assertOpenApiRequest(Request::create('/cookie/form/explode/string', cookies: $cookies));
                $this->fail('Expected the request assertion to fail.');
            } catch (AssertionFailedError $e) {
                $this->assertStringContainsString('[GSO108]', $e->getMessage());
            }
        }
    }

    #[Test]
    public function request_failure_curl_includes_cookies_as_a_redacted_header(): void
    {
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
            $this->assertOpenApiRequest($request);
            $this->fail('Expected the request assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("-H 'cookie: <redacted>'", $e->getMessage());
            $this->assertStringNotContainsString('secret-session', $e->getMessage());
        }
    }

    #[Test]
    public function unsupported_http_method_fails_with_clear_message(): void
    {
        $request = Request::create('/v1/pets', 'TRACE');
        $response = new JsonResponse(['data' => []]);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('unsupported HTTP method');

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function successful_request_records_request_coverage(): void
    {
        $request = Request::create('/v1/pets', 'GET');

        $this->assertOpenApiRequest($request);

        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('petstore-3.0', $covered);
        $this->assertArrayHasKey('GET /v1/pets', $covered['petstore-3.0']);
    }

    #[Test]
    public function streamed_response_fails_with_buffered_response_message(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new StreamedResponse(static function (): void {
            echo '{"data":[]}';
        });

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('requires buffered responses');

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function malformed_json_response_body_fails_with_clear_message(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new Response('{"data": [', 200, ['Content-Type' => 'application/json']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageMatches('~^OpenAPI schema validation failed for GET /v1/pets \(spec: petstore-3\.0\):\n\[GSO216\] .+\nReproduce: curl -X GET~');

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function malformed_json_response_body_is_one_failure_with_a_document_in_json_mode(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);
        $before = $this->getCount();

        try {
            $this->assertOpenApiResponse(new Response('{"data": [', 200, ['Content-Type' => 'application/json']), Request::create('/v1/pets', 'GET'));
        } catch (AssertionFailedError $e) {
            $this->assertSame(1, $this->getCount() - $before);
            /** @var array{spec: string, issues: list<array<string, mixed>>} $document */
            $document = json_decode(explode("\n", $e->getMessage(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('petstore-3.0', $document['spec']);
            $this->assertCount(1, $document['issues']);
            $this->assertSame(['GSO216', 'response.body', 'parse', 'GET'], [
                $document['issues'][0]['code'],
                $document['issues'][0]['category'],
                $document['issues'][0]['keyword'],
                $document['issues'][0]['method'],
            ]);

            return;
        } finally {
            ValidationOutput::reset();
        }
        $this->fail('Expected the malformed response body to fail.');
    }

    #[Test]
    public function malformed_json_request_body_without_content_type_adds_hint(): void
    {
        // Request::create() forces a Content-Type on POST bodies; drop it so
        // the no-Content-Type hint branch in extractSymfonyJsonBody() runs.
        $request = Request::create('/v1/pets', 'POST', [], [], [], [], '{"name": ');
        $request->headers->remove('Content-Type');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageMatches('~^OpenAPI request validation failed for POST /v1/pets \(spec: petstore-3\.0\):\n\[GSO116\] .+no Content-Type header was present on the request.*\nReproduce: curl -X POST~');

        $this->assertOpenApiRequest($request);
    }

    #[Test]
    public function literal_null_response_body_without_content_type_fails_loudly(): void
    {
        // Issue #246: a response body of the literal JSON `null` with no
        // Content-Type is type-checked against the schema, not silently read
        // as an absent body. GET /v1/pets declares a `type: object` 200
        // schema, so a null body is a contract violation surfaced as a schema
        // type error rather than the misleading "Response body is empty".
        $request = Request::create('/v1/pets', 'GET');
        $response = new Response('null', 200);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('must match the type');

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function scalar_response_body_without_content_type_is_type_checked(): void
    {
        // Issue #246: a scalar JSON body (here the integer `123`) is decoded
        // and type-checked against the schema rather than being treated as no
        // body. Regression guard — the Symfony adapter's `mixed` body shape
        // already handled scalars; this pins that the #246 fix keeps it so.
        $request = Request::create('/v1/pets', 'GET');
        $response = new Response('123', 200);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('must match the type');

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function literal_null_request_body_without_content_type_fails_loudly(): void
    {
        // Issue #246: a request body of the literal JSON `null` with no
        // Content-Type is type-checked against the requestBody schema. POST
        // /v1/pets requires a `type: object` body, so a null body fails
        // loudly. Request::create() forces a Content-Type on POST bodies;
        // drop it so the no-Content-Type path runs.
        $request = Request::create('/v1/pets', 'POST', [], [], [], [], 'null');
        $request->headers->remove('Content-Type');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('must match the type');

        $this->assertOpenApiRequest($request);
    }

    #[Test]
    public function non_json_response_body_passes_as_null_body(): void
    {
        $request = Request::create('/v1/pets/123', 'DELETE');
        $response = new Response('<html><body>done</body></html>', 204, ['Content-Type' => 'text/html']);

        $this->assertOpenApiResponse($response, $request);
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
        $request = Request::create('/v1/pets', 'GET');
        $response = new Response(
            'not json at all',
            200,
            ['Content-Type' => 'application/jsonsomethingweird'],
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage(
            "Response Content-Type 'application/jsonsomethingweird' is not defined",
        );

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function json_content_type_with_charset_is_validated(): void
    {
        $request = Request::create('/v1/pets', 'GET');
        $response = new JsonResponse(['data' => [['id' => 1, 'name' => 'Fido']]]);
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    public function extra_skip_response_code_does_not_leak_into_later_calls(): void
    {
        $request = Request::create('/v1/pets', 'POST');

        // The per-call ['409'] skip uses a one-off validator and must not
        // pollute the cached validator used by the next call.
        $this->assertOpenApiResponse(
            new JsonResponse(['wrong_key' => 'value'], 409),
            $request,
            extraSkipResponseCodes: ['409'],
        );

        $this->expectException(AssertionFailedError::class);
        $this->assertOpenApiResponse(
            new JsonResponse(['wrong_key' => 'value'], 409),
            $request,
        );
    }

    #[Test]
    #[OpenApiSpec('request-validation-skip')]
    public function invalid_request_with_documented_4xx_status_is_downgraded(): void
    {
        // POST /exact-422 requires a `name`; an empty body fails request
        // validation, but a documented 422 response downgrades it to skipped.
        $request = Request::create('/exact-422', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        $this->assertOpenApiRequest($request, 422);
    }

    #[Test]
    #[OpenApiSpec('request-validation-skip')]
    public function invalid_request_with_undocumented_status_still_fails(): void
    {
        // /no-4xx documents only 200 and 500 — a 422 response is undocumented,
        // so the request-validation failure is NOT downgraded.
        $request = Request::create('/no-4xx', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('OpenAPI request validation failed for POST /no-4xx');

        $this->assertOpenApiRequest($request, 422);
    }

    #[Test]
    #[OpenApiSpec('request-validation-skip')]
    public function invalid_request_with_2xx_status_is_not_downgraded(): void
    {
        // 200 does not match the documented-4xx skip pattern, so the failure stands.
        $request = Request::create('/exact-422', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        $this->expectException(AssertionFailedError::class);
        $this->assertOpenApiRequest($request, 200);
    }

    #[Test]
    #[OpenApiSpec('nested-empty-object')]
    public function nested_empty_object_round_trips_through_request_and_response(): void
    {
        // Issue #559: json_decode(..., false) at extractSymfonyJsonBody()
        // decodes a nested `{}` as an empty object, not `[]` flattened by
        // assoc decoding, on both the request and response side.
        $request = Request::create(
            '/echo',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"reasoning":{}}',
        );

        $this->assertOpenApiRequest($request);

        $response = new Response('{"reasoning":{}}', 200, ['Content-Type' => 'application/json']);

        $this->assertOpenApiResponse($response, $request);
    }

    #[Test]
    #[OpenApiSpec('form-response')]
    public function form_response_body_is_validated_against_its_schema(): void
    {
        // Issue #488: an urlencoded response body is parsed and validated.
        $request = Request::create('/form-response', 'GET');
        $headers = ['Content-Type' => 'application/x-www-form-urlencoded'];

        $this->assertOpenApiResponse(new Response('token=abc', 200, $headers), $request);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('/expires_in');

        $this->assertOpenApiResponse(new Response('token=abc&expires_in=soon', 200, $headers), $request);
    }
}
