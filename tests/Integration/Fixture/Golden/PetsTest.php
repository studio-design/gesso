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
 * conforming responses, one strict-required drift (`tag`) and one contract
 * violation, so every run shape shows a failure, coverage and a strict
 * diagnostic.
 */
final class PetsTest extends TestCase
{
    use OpenApiAssertions;

    #[Test]
    public function lists_pets(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '[{"id":1,"name":"Rex","tag":"dog"}]'),
            new Request('GET', 'https://example.test/pets'),
        );
    }

    #[Test]
    public function shows_a_pet(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '{"id":1,"name":"Rex"}'),
            new Request('GET', 'https://example.test/pets/1'),
        );
    }

    #[Test]
    public function misses_a_pet(): void
    {
        $this->assertOpenApiResponse(
            new Response(404),
            new Request('GET', 'https://example.test/pets/99'),
        );
    }

    #[Test]
    public function returns_a_name_of_the_wrong_type(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '{"id":2,"name":42}'),
            new Request('GET', 'https://example.test/pets/2'),
        );
    }
}
