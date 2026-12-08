<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\Golden;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Tests\Integration\Golden\RunShapeGoldenTest;

/**
 * Part of the golden-output fixture project run by {@see RunShapeGoldenTest}:
 * a response under an `anyOf` root, which strict-required reports as an
 * unwalkable NOTE.
 */
final class EitherTest extends TestCase
{
    use OpenApiAssertions;

    #[Test]
    public function returns_one_shape(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '{"a":"x"}'),
            new Request('GET', 'https://example.test/either'),
        );
    }
}
