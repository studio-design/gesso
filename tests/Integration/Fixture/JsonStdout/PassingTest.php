<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\JsonStdout;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Psr7\OpenApiAssertions;

final class PassingTest extends TestCase
{
    use OpenApiAssertions;

    #[Test]
    public function scalar_body_matches_the_contract(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '1'),
            new Request('GET', 'https://example.test/body/scalar'),
        );
    }
}
