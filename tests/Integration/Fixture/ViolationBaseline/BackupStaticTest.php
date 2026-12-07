<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\BackupStaticProperties;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Tests\Integration\ViolationBaselineIsolationIntegrationTest;

/**
 * The violations of {@see ShardATest} and {@see ShardBTest} in two
 * consecutive tests that back up static properties, run by
 * {@see ViolationBaselineIsolationIntegrationTest} (issue #858).
 */
#[BackupStaticProperties(true)]
final class BackupStaticTest extends TestCase
{
    use OpenApiAssertions;

    #[Test]
    public function scalar_body_violates_the_contract(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '"wrong"'),
            new Request('GET', 'https://example.test/body/scalar'),
        );
    }

    #[Test]
    public function null_body_violates_the_contract(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '1'),
            new Request('GET', 'https://example.test/body/null'),
        );
    }
}
