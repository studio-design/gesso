<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\JsonStdout;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Psr7\OpenApiAssertions;

/** Passes, but leaves the run-level undocumented-property gate a finding. */
final class UndocumentedPropertyTest extends TestCase
{
    use OpenApiAssertions;

    #[Test]
    public function response_carries_an_undocumented_property(): void
    {
        $this->assertOpenApiResponse(
            new Response(201, ['Content-Type' => 'application/json', 'X-Trace' => 't'], '{"id":1,"extra":true}'),
            new Request('POST', 'https://example.test/widgets/1'),
        );
    }
}
