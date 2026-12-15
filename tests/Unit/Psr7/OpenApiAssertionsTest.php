<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Psr7;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_keys;

final class OpenApiAssertionsTest extends TestCase
{
    use OpenApiAssertions;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::reset();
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

        $this->assertSame(['POST /widgets/{id}'], array_keys(OpenApiCoverageTracker::getCovered()['psr7'] ?? []));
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
    public function request_assertion_failure_includes_curl_with_json_body(): void
    {
        $request = new Request(
            'POST',
            'https://example.test/widgets/42',
            ['Content-Type' => 'application/json'],
            '{"message":123}',
        );

        try {
            $this->assertOpenApiRequest($request);
            $this->fail('Expected the PSR-7 request assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Reproduce: curl -X POST', $e->getMessage());
            $this->assertStringContainsString('--data \'{"message":123}\'', $e->getMessage());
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
    public function unreadable_seekable_stream_degrades_to_a_bodyless_curl(): void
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
            $this->assertStringContainsString('Reproduce: curl -X GET', $e->getMessage());
            $this->assertStringNotContainsString('--data', $e->getMessage());
        }
    }

    #[Test]
    public function stream_cursor_is_restored_even_when_reading_the_body_throws(): void
    {
        $stream = FnStream::decorate(Utils::streamFor('{"x":1}'), [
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
            $this->assertStringNotContainsString('--data', $e->getMessage());
        }
    }

    protected function openApiSpec(): string
    {
        return 'psr7';
    }
}
