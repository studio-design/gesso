<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\AssertionFailedError;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Spec\OpenApiSpecLoader;

/**
 * A process-isolated test runs in a child process where Gesso's extension
 * is not bootstrapped, so it configures the spec itself, and it proves the
 * assertion reached the `type` violation rather than failing for a
 * configuration reason.
 */
trait CatchesTheScalarBodyViolation
{
    use OpenApiAssertions;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    protected function openApiSpec(): string
    {
        return 'psr7';
    }

    private function assertTheScalarBodyViolationIsCaught(): void
    {
        try {
            $this->assertOpenApiResponse(
                new Response(200, ['Content-Type' => 'application/json'], '"wrong"'),
                new Request('GET', 'https://example.test/body/scalar'),
            );
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('GET /body/scalar (spec: psr7)', $e->getMessage());
            // GSO212 is a `response.body` `type` violation.
            $this->assertStringContainsString('[GSO212] response GET /body/scalar 200', $e->getMessage());

            return;
        }

        $this->fail('Expected the response body violation to fail the assertion.');
    }
}
