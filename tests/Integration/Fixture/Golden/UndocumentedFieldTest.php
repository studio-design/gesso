<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\Golden;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Psr7\OpenApiAssertions;
use Studio\Gesso\Tests\Integration\Golden\StrictBaselineCliGoldenTest;

/**
 * Part of the golden-output fixture project, added only by the
 * strict-additional-properties cases of {@see StrictBaselineCliGoldenTest}:
 * a conforming response with a property the schema does not declare.
 */
final class UndocumentedFieldTest extends TestCase
{
    use OpenApiAssertions;

    #[Test]
    public function returns_an_undocumented_field(): void
    {
        $this->assertOpenApiResponse(
            new Response(200, ['Content-Type' => 'application/json'], '{"id":3,"name":"Rex","nickname":"R"}'),
            new Request('GET', 'https://example.test/pets/3'),
        );
    }
}
