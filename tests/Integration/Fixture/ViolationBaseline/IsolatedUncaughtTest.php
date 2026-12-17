<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Tests\Integration\ViolationBaselineIsolationIntegrationTest;

/**
 * {@see ShardATest}'s violation, uncaught, in a process-isolated test: only
 * the baseline applied in the child process (PHPUnit 13.4+, issue #865) lets
 * it pass. Run by {@see ViolationBaselineIsolationIntegrationTest}.
 */
final class IsolatedUncaughtTest extends TestCase
{
    use OpenApiAssertions;

    #[Test]
    #[RunInSeparateProcess]
    public function scalar_body_violates_the_contract(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '"wrong"'),
            new Request('GET', 'https://example.test/body/scalar'),
        );
    }
}
