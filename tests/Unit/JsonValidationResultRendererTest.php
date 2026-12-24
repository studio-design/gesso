<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\JsonValidationResultRenderer;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\SchemaOrigin;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\ValidationIssue;

use function file_get_contents;

class JsonValidationResultRendererTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    #[Test]
    public function failure_serialises_issues_with_all_fields(): void
    {
        $result = OpenApiValidationResult::failure(
            ['[/name] The data (integer) must match the type: string', 'query error'],
            '/v1/pets',
            matchedContentType: 'application/json',
            issues: [
                new ValidationIssue(
                    'request.body',
                    '[/name] The data (integer) must match the type: string',
                    instancePath: '/name',
                    keyword: 'type',
                    method: 'POST',
                    path: '/v1/pets',
                    contentType: 'application/json',
                    schemaPointer: '/properties/name/type',
                    actual: '42',
                    expected: '"string"',
                ),
                new ValidationIssue(
                    'request.parameter.query',
                    'query error',
                    method: 'POST',
                    path: '/v1/pets',
                    parameter: 'limit',
                ),
            ],
        );

        $decoded = self::decode(JsonValidationResultRenderer::render($result));

        $this->assertSame(1, $decoded['schema_version']);
        $this->assertSame('studio-design/gesso', $decoded['tool']['name']);
        $this->assertIsString($decoded['tool']['version']);
        $this->assertSame('failure', $decoded['outcome']);
        $this->assertSame(
            ['method' => null, 'path' => '/v1/pets', 'status_code' => null, 'content_type' => 'application/json'],
            $decoded['matched'],
        );
        $this->assertNull($decoded['skip_reason']);
        $this->assertNull($decoded['reproduce_command']);
        $this->assertSame(
            [
                [
                    'code' => 'GSO112',
                    'docs_url' => 'https://studio-design.github.io/gesso/3.x/failure-codes#gso112',
                    'category' => 'request.body',
                    'message' => '[/name] The data (integer) must match the type: string',
                    'instance_path' => '/name',
                    'keyword' => 'type',
                    'schema_pointer' => '/properties/name/type',
                    'actual' => '42',
                    'expected' => '"string"',
                    'schema_origin' => null,
                    'properties' => null,
                    'parameter' => null,
                    'method' => 'POST',
                    'path' => '/v1/pets',
                    'status_code' => null,
                    'content_type' => 'application/json',
                ],
                [
                    'code' => 'GSO105',
                    'docs_url' => 'https://studio-design.github.io/gesso/3.x/failure-codes#gso105',
                    'category' => 'request.parameter.query',
                    'message' => 'query error',
                    'instance_path' => null,
                    'keyword' => null,
                    'schema_pointer' => null,
                    'actual' => null,
                    'expected' => null,
                    'schema_origin' => null,
                    'properties' => null,
                    'parameter' => 'limit',
                    'method' => 'POST',
                    'path' => '/v1/pets',
                    'status_code' => null,
                    'content_type' => null,
                ],
            ],
            $decoded['issues'],
        );
    }

    #[Test]
    public function success_serialises_with_empty_issues(): void
    {
        $result = OpenApiValidationResult::success('/v1/pets', '200', 'application/json');

        $decoded = self::decode(JsonValidationResultRenderer::render($result));

        $this->assertSame('success', $decoded['outcome']);
        $this->assertSame(
            ['method' => null, 'path' => '/v1/pets', 'status_code' => '200', 'content_type' => 'application/json'],
            $decoded['matched'],
        );
        $this->assertNull($decoded['skip_reason']);
        $this->assertSame([], $decoded['issues']);
    }

    #[Test]
    public function skipped_serialises_the_reason(): void
    {
        $result = OpenApiValidationResult::skipped('/v1/pets', 'undocumented 5xx', '503');

        $decoded = self::decode(JsonValidationResultRenderer::render($result));

        $this->assertSame('skipped', $decoded['outcome']);
        $this->assertSame('undocumented 5xx', $decoded['skip_reason']);
        $this->assertSame('503', $decoded['matched']['status_code']);
        $this->assertSame([], $decoded['issues']);
    }

    #[Test]
    public function a_result_built_without_the_operation_has_no_spec_or_method(): void
    {
        $decoded = self::decode(JsonValidationResultRenderer::render(OpenApiValidationResult::success('/v1/pets')));

        $this->assertNull($decoded['spec']);
        $this->assertNull($decoded['matched']['method']);
    }

    #[Test]
    public function the_operation_and_a_schema_origin_are_rendered(): void
    {
        $result = OpenApiValidationResult::failure(
            ['boom'],
            issues: [new ValidationIssue('response.body', 'boom', schemaOrigin: new SchemaOrigin('schemas/pet.json', '/components/schemas/Pet'))],
            specName: 'front',
            matchedMethod: 'QUERY',
        );

        $decoded = self::decode(JsonValidationResultRenderer::render($result));

        $this->assertSame('front', $decoded['spec']);
        $this->assertSame('QUERY', $decoded['matched']['method']);
        $this->assertSame(['file' => 'schemas/pet.json', 'pointer' => '/components/schemas/Pet'], $decoded['issues'][0]['schema_origin']);
    }

    #[Test]
    public function an_explicit_unknown_issue_keeps_its_category_and_code(): void
    {
        $result = OpenApiValidationResult::failure(['some error'], issues: [new ValidationIssue('unknown', 'some error')]);

        $decoded = self::decode(JsonValidationResultRenderer::render($result));

        $this->assertCount(1, $decoded['issues']);
        $this->assertSame('unknown', $decoded['issues'][0]['category']);
        $this->assertSame('GSO001', $decoded['issues'][0]['code']);
        $this->assertSame('some error', $decoded['issues'][0]['message']);
    }

    #[Test]
    public function reproduce_command_is_embedded_verbatim(): void
    {
        $result = OpenApiValidationResult::failure(['boom'], issues: [new ValidationIssue('unknown', 'boom')]);
        $command = "curl -X POST 'https://api.test/v1/pets' -H 'Authorization: <redacted>'";

        $decoded = self::decode(JsonValidationResultRenderer::render($result, $command));

        $this->assertSame($command, $decoded['reproduce_command']);
    }

    #[Test]
    public function document_is_pretty_printed_with_trailing_newline(): void
    {
        $document = JsonValidationResultRenderer::render(OpenApiValidationResult::success());

        $this->assertStringEndsWith("}\n", $document);
        $this->assertStringContainsString("\n    \"schema_version\": 1", $document);
        // Unescaped slashes keep categories and pointers readable.
        $this->assertStringNotContainsString('\\/', $document);
    }

    #[Test]
    public function the_documented_sample_is_real_renderer_output(): void
    {
        // docs/samples/validation.json is the only committed example of the
        // schema_version 1 document; regenerate it from this exact scenario
        // when the renderer or validator output changes.
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');

        try {
            $result = (new OpenApiRequestValidator())->validate(
                'petstore-3.0',
                'POST',
                '/v1/pets',
                ['dryRun' => 'maybe'],
                ['Content-Type' => ['application/json']],
                DecodedBody::present(['name' => 42]),
                'application/json',
            );
            $document = JsonValidationResultRenderer::render(
                $result,
                "curl -X POST 'https://api.example.test/v1/pets?dryRun=maybe' -H 'Authorization: <redacted>' -H 'Content-Type: application/json' --data '{\"name\":42}'",
            );
        } finally {
            OpenApiSpecLoader::reset();
        }

        $expected = self::decode((string) file_get_contents(__DIR__ . '/../../docs/samples/validation.json'));
        $actual = self::decode($document);
        // The running tool version depends on the checkout (branch, tag);
        // the committed sample pins the main-branch rendering.
        $actual['tool']['version'] = $expected['tool']['version'];

        // Validator message prose is explicitly outside the compatibility
        // surface (docs/versioning.md), so an allowed opis wording change
        // must not fail this pin — compare the stable structure and context
        // and only require that every message is a non-empty string.
        $this->assertSame(
            $this->withNormalizedMessages($expected),
            $this->withNormalizedMessages($actual),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $document): array
    {
        return self::assertMatchesPublishedSchema('validation', $document);
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private function withNormalizedMessages(array $document): array
    {
        $this->assertIsArray($document['issues']);
        foreach ($document['issues'] as $index => $issue) {
            $this->assertIsArray($issue);
            $this->assertArrayHasKey('message', $issue);
            $this->assertIsString($issue['message']);
            $this->assertNotSame('', $issue['message']);
            $issue['message'] = '<any non-empty string>';
            $document['issues'][$index] = $issue;
        }

        return $document;
    }
}
