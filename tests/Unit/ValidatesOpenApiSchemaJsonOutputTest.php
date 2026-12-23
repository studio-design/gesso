<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Helpers\CreatesTestResponse;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;

use function explode;
use function json_encode;
use function putenv;

require_once __DIR__ . '/../Helpers/LaravelConfigMock.php';

class ValidatesOpenApiSchemaJsonOutputTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    use CreatesTestResponse;
    use ValidatesOpenApiSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
        LegacyIdentity::resetEnvForTesting('GESSO_VALIDATION_FORMAT');
        ValidationOutput::reset();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        LegacyIdentity::resetEnvForTesting('GESSO_VALIDATION_FORMAT');
        ValidationOutput::reset();
        parent::tearDown();
    }

    #[Test]
    public function response_assertion_failure_renders_the_json_document_after_the_header(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Json);
        $body = (string) json_encode(
            ['data' => [['id' => 'not-an-integer', 'name' => 'Fido']]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            [$header, $document] = explode("\n", $e->getMessage(), 2);

            $this->assertSame(
                'OpenAPI schema validation failed for GET /v1/pets (spec: petstore-3.0):',
                $header,
            );

            /** @var array<string, mixed> $decoded */
            $decoded = self::assertMatchesPublishedSchema('validation', $document);
            $this->assertSame(1, $decoded['schema_version']);
            $this->assertSame('failure', $decoded['outcome']);
            $this->assertSame('petstore-3.0', $decoded['spec']);
            $this->assertSame('GET', $decoded['matched']['method']);
            $this->assertSame('response.body', $decoded['issues'][0]['category']);
            $this->assertSame('/data/0/id', $decoded['issues'][0]['instance_path']);
            $this->assertNull($decoded['issues'][0]['schema_origin']);
            $this->assertStringContainsString('curl -X GET', $decoded['reproduce_command']);
        }
    }

    #[Test]
    public function json_mode_is_selected_by_the_environment_variable(): void
    {
        putenv('GESSO_VALIDATION_FORMAT=json');
        $body = (string) json_encode(['wrong_key' => 'value'], JSON_THROW_ON_ERROR);
        $response = $this->makeTestResponse($body, 200);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('"schema_version": 1', $e->getMessage());
            $this->assertStringNotContainsString("\nReproduce: ", $e->getMessage());
            $this->assertStringNotContainsString('Failed asserting that false is true.', $e->getMessage());
        }
    }

    #[Test]
    public function agent_mode_renders_one_line_per_issue_and_ends_with_the_explain_hint(): void
    {
        ValidationOutput::use(ValidationOutputFormat::Agent);
        $body = (string) json_encode(
            ['data' => [['id' => 'not-an-integer', 'name' => 'Fido']]],
            JSON_THROW_ON_ERROR,
        );
        $response = $this->makeTestResponse($body, 200);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $lines = explode("\n", $e->getMessage());

            $this->assertStringStartsWith('[GSO212] [/data/0/id] ', $lines[0]);
            $this->assertStringContainsString(' | response GET /v1/pets 200 application/json schema=', $lines[0]);
            $this->assertStringContainsString(' actual="not-an-integer" ', $lines[0]);
            $this->assertSame('Context: OpenAPI schema validation failed for GET /v1/pets (spec: petstore-3.0)', $lines[1]);
            $this->assertStringStartsWith('Reproduce: curl -X GET', $lines[2]);
            $this->assertSame('Explain: vendor/bin/gesso explain GSO212', $lines[3]);
            $this->assertCount(4, $lines);
        }
    }

    #[Test]
    public function text_mode_failure_is_unchanged_by_default(): void
    {
        $body = (string) json_encode(['wrong_key' => 'value'], JSON_THROW_ON_ERROR);
        $response = $this->makeTestResponse($body, 200);

        try {
            $this->assertOpenApiResponse($response, HttpMethod::GET, '/v1/pets');
            $this->fail('Expected the response assertion to fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("Reproduce: curl -X GET '/v1/pets'", $e->getMessage());
            $this->assertStringContainsString('Failed asserting that false is true.', $e->getMessage());
            $this->assertStringNotContainsString('schema_version', $e->getMessage());
        }
    }

    protected function openApiSpec(): string
    {
        return 'petstore-3.0';
    }
}
