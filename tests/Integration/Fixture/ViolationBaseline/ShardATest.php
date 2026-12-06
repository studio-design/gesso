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
 * One baselined violation (a string where `psr7` declares an integer), run
 * as one shard by {@see ViolationBaselineMergeIntegrationTest}.
 */
final class ShardATest extends TestCase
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
}
