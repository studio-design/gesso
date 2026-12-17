<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Integration\ViolationBaselineIsolationIntegrationTest;

/**
 * A valid `oneOf` exchange that `strict.required.per_call = warn` answers
 * with a one-shot NOTE, in a process-isolated test, run twice by
 * {@see ViolationBaselineIsolationIntegrationTest} (issue #865).
 */
final class IsolatedPerCallNoteTest extends TestCase
{
    use OpenApiAssertions;

    /** Before PHPUnit 13.4 nothing configures the child, so the test does. */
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

    #[Test]
    #[RunInSeparateProcess]
    public function first_cat(): void
    {
        $this->assertTheCatExchange();
    }

    #[Test]
    #[RunInSeparateProcess]
    public function second_cat(): void
    {
        $this->assertTheCatExchange();
    }

    protected function openApiSpec(): string
    {
        return 'composition';
    }

    private function assertTheCatExchange(): void
    {
        $this->assertOpenApiResponse(
            new Response(201, ['Content-Type' => 'application/json'], '{"kind":"cat","meow":true}'),
            new Request('POST', 'https://example.test/v1/pets/oneOf', ['Content-Type' => 'application/json'], '{"kind":"cat","meow":true}'),
        );
    }
}
