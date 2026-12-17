<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Attribute\OpenApiSpec;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\CreatesTestResponse;

use function json_encode;

#[OpenApiSpec('petstore-3.0')]
class ValidatesOpenApiSchemaAttributeTest extends TestCase
{
    use CreatesTestResponse;
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        parent::tearDown();
    }

    #[Test]
    public function class_level_attribute_resolves_spec(): void
    {
        $body = (string) json_encode(
            ['data' => [['id' => 1, 'name' => 'Fido', 'tag' => null]]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );
    }

    #[Test]
    #[OpenApiSpec('petstore-3.1')]
    public function method_level_attribute_overrides_class_level(): void
    {
        $body = (string) json_encode(
            ['data' => [['id' => 1, 'name' => 'Fido', 'tag' => null]]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200);

        $this->assertOpenApiResponse(
            $response,
            HttpMethod::GET,
            '/v1/pets',
        );

        // Verify coverage was recorded under the method-level spec name
        $covered = OpenApiCoverageTracker::current()->getCoveredOn();
        $this->assertArrayHasKey('petstore-3.1', $covered);
    }

    #[Test]
    #[OpenApiSpec('item-schema-streams-3.2')]
    public function a_buffered_stream_response_with_a_bad_item_fails_and_names_it(): void
    {
        $response = $this->makeTestResponse("{\"level\":\"info\",\"message\":\"a\"}\n{\"level\":\"info\"}\n", 200, ['Content-Type' => 'application/jsonl']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('[/1]');

        $this->assertOpenApiResponse($response, HttpMethod::GET, '/logs');
    }
}
