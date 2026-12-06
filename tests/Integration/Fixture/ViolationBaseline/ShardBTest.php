<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Tests\Integration\ViolationBaselineMergeIntegrationTest;

/**
 * One baselined violation (an integer where `psr7` declares null), run as
 * the other shard by {@see ViolationBaselineMergeIntegrationTest}.
 */
final class ShardBTest extends TestCase
{
    use OpenApiAssertions;

    #[Test]
    public function null_body_violates_the_contract(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '1'),
            new Request('GET', 'https://example.test/body/null'),
        );
    }
}
