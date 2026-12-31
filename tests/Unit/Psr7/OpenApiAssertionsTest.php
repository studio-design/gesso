<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Psr7;

use const JSON_THROW_ON_ERROR;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Psr7\RequestReproduction;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\ValidationOutputFormat;

use function array_keys;
use function explode;
use function getenv;
use function json_decode;
use function putenv;
use function str_repeat;

final class OpenApiAssertionsTest extends TestCase
{
    use OpenApiAssertions;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function a_response_without_a_request_or_method_and_path_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('assertOpenApiResponse() needs the request, or both method: and path:.');

        $this->assertOpenApiResponse(new Response(200), path: '/widgets/42');
    }

    #[Test]
    public function asserts_a_psr7_response_for_an_explicit_operation(): void
    {
        $response = new Response(
            201,
            ['Content-Type' => 'application/json', 'X-Trace' => 'trace-1'],
            '{"id":42}',
        );

        $this->assertOpenApiResponse($response, method: 'POST', path: '/widgets/42');
        $this->assertOpenApiResponse($response, method: 'post', path: '/widgets/{id}');

        $this->assertSame(['POST /widgets/{id}'], array_keys(OpenApiCoverageTracker::current()->getCoveredOn()['psr7'] ?? []));
    }

    #[Test]
    public function an_undocumented_500_fails_by_default(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Status code 503 not defined');

        $this->assertOpenApiResponse(new Response(503), method: 'POST', path: '/widgets/42');
    }

    #[Test]
    public function assertion_failure_includes_the_operation_and_spec(): void
    {
        $request = new Request('GET', 'https://example.test/body/scalar');
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the PSR-7 assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('GET /body/scalar', $e->getMessage());
            $this->assertStringContainsString('spec: psr7', $e->getMessage());
        }
    }

    #[Test]
    public function assertion_failure_includes_a_redacted_curl_reproduction(): void
    {
        $request = new Request(
            'GET',
            'https://example.test/body/scalar',
            ['Authorization' => 'Bearer real-token'],
        );
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the PSR-7 assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString(
                "Reproduce: curl -X GET 'https://example.test/body/scalar'",
                $e->getMessage(),
            );
            $this->assertStringContainsString("-H 'Authorization: <redacted>'", $e->getMessage());
            $this->assertStringNotContainsString('real-token', $e->getMessage());
        }
    }

    #[Test]
    #[TestWith([ValidationOutputFormat::Text])]
    #[TestWith([ValidationOutputFormat::Agent])]
    #[TestWith([ValidationOutputFormat::Json])]
    public function request_assertion_failure_includes_curl_with_redacted_json_body(ValidationOutputFormat $format): void
    {
        $request = new Request(
            'POST',
            'https://example.test/widgets/42',
            ['Content-Type' => 'application/json'],
            '{"message":123,"accounts":[{"api_key":"fixture-credential"}]}',
        );

        $previous = getenv('GESSO_VALIDATION_FORMAT');
        putenv('GESSO_VALIDATION_FORMAT=' . $format->value);

        try {
            $this->assertOpenApiRequest($request);
            $this->fail('Expected the PSR-7 request assertion to fail.');
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
            $this->assertStringNotContainsString('fixture-credential', $message);
            if ($format === ValidationOutputFormat::Json) {
                $message = json_decode(explode("\n", $message, 2)[1], true, flags: JSON_THROW_ON_ERROR)['reproduce_command'];
            } else {
                $this->assertStringContainsString('Reproduce: curl -X POST', $message);
            }
            $this->assertStringContainsString('--data \'{"message":123,"accounts":[{"api_key":"<redacted>"}]}\'', $message);
        } finally {
            putenv($previous === false ? 'GESSO_VALIDATION_FORMAT' : 'GESSO_VALIDATION_FORMAT=' . $previous);
        }
    }

    #[Test]
    public function operation_assertion_failure_includes_a_method_and_path_curl(): void
    {
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiResponse($response, method: 'GET', path: '/body/scalar');
            $this->fail('Expected the PSR-7 assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("Reproduce: curl -X GET '/body/scalar'", $e->getMessage());
        }
    }

    #[Test]
    public function successful_assertion_does_not_disturb_the_request_body_stream_cursor(): void
    {
        $request = new Request('GET', 'https://example.test/body/scalar', [], 'ignored-body');
        $request->getBody()->seek(3);
        $response = new Response(200, ['Content-Type' => 'application/json'], '5');

        $this->assertOpenApiResponse($response, $request);

        $this->assertSame(3, $request->getBody()->tell());
    }

    #[Test]
    public function failed_assertion_restores_the_request_body_stream_cursor(): void
    {
        $request = new Request('GET', 'https://example.test/body/scalar', [], 'ignored-body');
        $request->getBody()->seek(3);
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the PSR-7 assertion to fail.');
        } catch (AssertionFailedError) {
            $this->assertSame(3, $request->getBody()->tell());
        }
    }

    #[Test]
    public function a_non_seekable_body_is_not_offered_as_a_runnable_request(): void
    {
        $source = Utils::streamFor(str_repeat('x', 65536));
        $stream = FnStream::decorate($source, ['isSeekable' => static fn(): bool => false]);
        $request = new Request('POST', '/widgets/42', ['Content-Type' => 'application/json'], $stream);

        $this->assertSame(CurlCommandFormatter::OMITTED, RequestReproduction::format($request));
        $this->assertSame(0, $source->tell());
    }

    #[Test]
    public function oversized_query_is_not_joined_into_a_second_string(): void
    {
        $uri = $this->createMock(UriInterface::class);
        $uri->method('getQuery')->willReturn(str_repeat('q', 65536));
        // PSR-7 1.x declares no return types. PHPUnit otherwise supplies
        // null for the missing components instead of the required strings.
        foreach (['getPath', 'getFragment', 'getHost', 'getUserInfo', 'getScheme'] as $component) {
            $uri->method($component)->willReturn('');
        }
        $uri->expects($this->never())->method('__toString');
        $request = $this->createStub(RequestInterface::class);
        $request->method('getUri')->willReturn($uri);

        $this->assertSame(CurlCommandFormatter::OMITTED, RequestReproduction::format($request));
    }

    #[Test]
    public function a_failed_rewind_omits_the_unavailable_reproduction(): void
    {
        $stream = FnStream::decorate(Utils::streamFor('{"x":1}'), [
            'rewind' => static function (): void {
                throw new RuntimeException('stream is not readable');
            },
        ]);
        $request = new Request('GET', 'https://example.test/body/scalar', ['Content-Type' => 'application/json'], $stream);
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the PSR-7 assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Reproduce: [omitted', $e->getMessage());
            $this->assertStringNotContainsString('curl -X', $e->getMessage());
        }
    }

    #[Test]
    public function stream_cursor_is_restored_even_when_reading_the_body_throws(): void
    {
        $stream = FnStream::decorate(Utils::streamFor('{"x":1}'), [
            'getSize' => static fn(): ?int => null,
            'read' => static function (): string {
                throw new RuntimeException('read failed mid-stream');
            },
        ]);
        $request = new Request('GET', 'https://example.test/body/scalar', ['Content-Type' => 'application/json'], $stream);
        $request->getBody()->seek(3);
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the PSR-7 assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertSame(3, $request->getBody()->tell());
            $this->assertStringContainsString('Reproduce: [omitted', $e->getMessage());
            $this->assertStringNotContainsString('curl -X', $e->getMessage());
        }
    }

    protected function openApiSpec(): string
    {
        return 'psr7';
    }
}
