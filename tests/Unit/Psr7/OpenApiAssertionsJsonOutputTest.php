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
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;

use function explode;
use function json_decode;
use function json_encode;
use function min;
use function putenv;
use function str_repeat;
use function strlen;
use function substr_count;

final class OpenApiAssertionsJsonOutputTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    use OpenApiAssertions;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        LegacyIdentity::resetEnvForTesting('GESSO_VALIDATION_FORMAT');
        ValidationOutput::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        LegacyIdentity::resetEnvForTesting('GESSO_VALIDATION_FORMAT');
        ValidationOutput::reset();
        parent::tearDown();
    }

    #[Test]
    public function large_requests_keep_the_response_failure_in_every_format(): void
    {
        foreach ([ValidationOutputFormat::Agent, ValidationOutputFormat::Text, ValidationOutputFormat::Json] as $format) {
            ValidationOutput::use($format);
            foreach ([65536, 1048576] as $size) {
                $request = new Request('POST', 'https://example.test/widgets/42?q=blue', ['X-Token' => 'token-1', 'Cookie' => 'session=s1', 'Content-Type' => 'application/json'], json_encode(['message' => str_repeat('a', $size)], JSON_THROW_ON_ERROR));
                $this->assertOpenApiRequest($request);
                $request->getBody()->seek(3);
                $response = new Response(201, ['Content-Type' => 'application/json', 'X-Trace' => 'trace-1'], '{"id":"wrong"}');

                try {
                    $this->assertOpenApiResponse($response, $request);
                    $this->fail('Expected the response assertion to fail.');
                } catch (AssertionFailedError $e) {
                    $message = $e->getMessage();
                    $this->assertSame(3, $request->getBody()->tell());
                    $this->assertStringContainsString('GSO212', $message);
                    $this->assertStringNotContainsString('curl -X', $message);
                    $this->assertLessThan(2048, strlen($message));
                    if ($format === ValidationOutputFormat::Json) {
                        $document = self::assertMatchesPublishedSchema('validation', explode("\n", $message, 2)[1]);
                        $this->assertNull($document['reproduce_command']);
                        $this->assertFalse($document['truncated']);
                        $this->assertSame('/id', $document['issues'][0]['instance_path']);
                        $this->assertSame('/properties/id/type', $document['issues'][0]['schema_pointer']);
                    } else {
                        $this->assertStringContainsString('Reproduce: [omitted', $message);
                        $this->assertStringContainsString('[/id]', $message);
                        if ($format === ValidationOutputFormat::Agent) {
                            $this->assertStringContainsString('Explain: vendor/bin/gesso explain GSO212', $message);
                        }
                    }
                }
            }
        }
    }

    #[Test]
    public function a_known_oversized_stream_is_not_copied_to_reproduce_a_failure(): void
    {
        $reads = 0;
        $read = static function () use (&$reads): string {
            $reads++;

            return '';
        };
        $stream = FnStream::decorate(Utils::streamFor(''), [
            'getSize' => static fn(): int => 1048576,
            'read' => $read,
            'getContents' => $read,
        ]);
        $request = new Request('GET', 'https://example.test/body/scalar', ['Content-Type' => 'application/json'], $stream);

        try {
            $this->assertOpenApiResponse(new Response(200, ['Content-Type' => 'application/json'], '"wrong"'), $request);
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertSame(0, $reads);
            $this->assertStringContainsString('Reproduce: [omitted', $e->getMessage());
        }
    }

    #[Test]
    public function an_unknown_size_stream_is_read_with_a_bound_and_restored(): void
    {
        $source = Utils::streamFor(str_repeat('a', 65536));
        $read = 0;
        $stream = FnStream::decorate($source, [
            'getSize' => static fn(): ?int => null,
            'read' => static function (int $length) use ($source, &$read): string {
                $chunk = $source->read(min($length, 500));
                $read += strlen($chunk);

                return $chunk;
            },
        ]);
        $request = new Request('POST', 'https://example.test/widgets/42', ['Content-Type' => 'application/json'], $stream);
        $stream->seek(7);
        $response = new Response(201, ['Content-Type' => 'application/json', 'X-Trace' => 'trace-1'], '{"id":"wrong"}');

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertSame(7, $stream->tell());
            $this->assertSame(CurlCommandFormatter::MAX_COMMAND_BYTES + 1, $read);
            $this->assertStringContainsString('Reproduce: [omitted', $e->getMessage());
        }
    }

    #[Test]
    public function both_failing_sides_survive_an_oversized_reproduction(): void
    {
        foreach ([ValidationOutputFormat::Agent, ValidationOutputFormat::Text, ValidationOutputFormat::Json] as $format) {
            ValidationOutput::use($format);
            $request = new Request('POST', 'https://example.test/widgets/42?q=blue', ['X-Token' => 'token-1', 'Cookie' => 'session=s1', 'Content-Type' => 'application/json'], '{"message":123}' . str_repeat(' ', 65536));
            $response = new Response(201, ['Content-Type' => 'application/json', 'X-Trace' => 'trace-1'], '{"id":"wrong"}');

            try {
                $this->assertOpenApiExchange($request, $response);
                $this->fail('Expected both sides to fail.');
            } catch (AssertionFailedError $e) {
                $message = $e->getMessage();
                $this->assertStringNotContainsString('curl -X', $message);
                if ($format === ValidationOutputFormat::Json) {
                    [, $blocks] = explode("[request]\n", $message, 2);
                    [$requestBlock, $responseBlock] = explode("[response]\n", $blocks, 2);
                    foreach (['GSO112' => $requestBlock, 'GSO212' => $responseBlock] as $code => $block) {
                        $document = self::assertMatchesPublishedSchema('validation', $block);
                        $this->assertSame($code, $document['issues'][0]['code']);
                        $this->assertNull($document['reproduce_command']);
                    }
                } else {
                    $agent = $format === ValidationOutputFormat::Agent;
                    $this->assertMatchesRegularExpression($agent ? '/^\[GSO112\] .* \| request POST /m' : '/^\[request\] \[GSO112\] /m', $message);
                    $this->assertMatchesRegularExpression($agent ? '/^\[GSO212\] .* \| response POST /m' : '/^\[response\] \[GSO212\] /m', $message);
                    $this->assertSame(1, substr_count($message, 'Reproduce: [omitted'));
                }
            }
        }
    }

    #[Test]
    public function response_assertion_failure_renders_the_json_document_after_the_header(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);
        $request = new Request('GET', 'https://example.test/body/scalar');
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the PSR-7 assertion to fail.');
        } catch (AssertionFailedError $e) {
            [$header, $document] = explode("\n", $e->getMessage(), 2);

            $this->assertSame(
                'OpenAPI PSR-7 response validation failed for GET /body/scalar (spec: psr7):',
                $header,
            );

            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($document, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(1, $decoded['schema_version']);
            $this->assertSame('failure', $decoded['outcome']);
            $this->assertSame('response.body', $decoded['issues'][0]['category']);
            $this->assertStringContainsString(
                "curl -X GET 'https://example.test/body/scalar'",
                $decoded['reproduce_command'],
            );
        }
    }

    #[Test]
    public function json_mode_is_selected_by_the_environment_variable(): void
    {
        putenv('GESSO_VALIDATION_FORMAT=json');
        $request = new Request('GET', 'https://example.test/body/scalar');
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiResponse($response, $request);
            $this->fail('Expected the PSR-7 assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('"schema_version": 1', $e->getMessage());
            $this->assertStringNotContainsString("\nReproduce: ", $e->getMessage());
        }
    }

    #[Test]
    public function exchange_failure_emits_one_labelled_document_per_failing_side(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);
        $request = new Request(
            'POST',
            'https://example.test/widgets/42',
            ['Content-Type' => 'application/json'],
            '{"message":123}',
        );
        $response = new Response(
            201,
            ['Content-Type' => 'application/json', 'X-Trace' => 'trace-1'],
            '{"id":"not-an-integer"}',
        );

        try {
            $this->assertOpenApiExchange($request, $response);
            $this->fail('Expected the PSR-7 exchange assertion to fail.');
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();

            [$header, $rest] = explode("\n", $message, 2);
            $this->assertSame(
                'OpenAPI PSR-7 exchange validation failed for POST /widgets/42 (spec: psr7):',
                $header,
            );

            $this->assertStringContainsString("[request]\n{", $message);
            $this->assertStringContainsString("[response]\n{", $message);

            [, $requestBlock] = explode("[request]\n", $rest, 2);
            [$requestDocument, $responseBlock] = explode("[response]\n", $requestBlock, 2);

            /** @var array<string, mixed> $requestDecoded */
            $requestDecoded = json_decode($requestDocument, true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $responseDecoded */
            $responseDecoded = json_decode($responseBlock, true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame('failure', $requestDecoded['outcome']);
            $this->assertSame('failure', $responseDecoded['outcome']);
            foreach ([$requestDecoded, $responseDecoded] as $decoded) {
                $this->assertSame('psr7', $decoded['spec']);
                $this->assertSame('POST', $decoded['matched']['method']);
            }
            $this->assertSame('response.body', $responseDecoded['issues'][0]['category']);
            $this->assertStringContainsString('curl -X POST', $requestDecoded['reproduce_command']);
            $this->assertSame($requestDecoded['reproduce_command'], $responseDecoded['reproduce_command']);
        }
    }

    #[Test]
    public function exchange_failure_with_one_failing_side_emits_only_that_block(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);
        $request = new Request('GET', 'https://example.test/body/scalar');
        $response = new Response(200, ['Content-Type' => 'application/json'], '"wrong"');

        try {
            $this->assertOpenApiExchange($request, $response);
            $this->fail('Expected the PSR-7 exchange assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringNotContainsString("[request]\n", $e->getMessage());
            $this->assertStringContainsString("[response]\n{", $e->getMessage());
        }
    }

    #[Test]
    public function exchange_failure_keeps_the_legacy_text_shape_by_default(): void
    {
        $request = new Request(
            'POST',
            'https://example.test/widgets/42',
            ['Content-Type' => 'application/json'],
            '{"message":123}',
        );
        $response = new Response(
            201,
            ['Content-Type' => 'application/json', 'X-Trace' => 'trace-1'],
            '{"id":"not-an-integer"}',
        );

        try {
            $this->assertOpenApiExchange($request, $response);
            $this->fail('Expected the PSR-7 exchange assertion to fail.');
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();

            $this->assertStringContainsString(
                "OpenAPI PSR-7 exchange validation failed for POST /widgets/42 (spec: psr7):\n",
                $message,
            );
            $this->assertStringContainsString('[request] ', $message);
            $this->assertStringContainsString('[response] ', $message);
            $this->assertSame(1, substr_count($message, 'Reproduce: '));
            $this->assertStringNotContainsString('schema_version', $message);
        }
    }

    protected function openApiSpec(): string
    {
        return 'psr7';
    }
}
