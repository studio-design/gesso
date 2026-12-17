<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\FailureOutput;
use Studio\Gesso\JsonValidationResultRenderer;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\ValidationIssue;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;

use function array_map;
use function json_decode;

/**
 * Issue #790: a schema issue names the component and the spec file the
 * failing schema was declared in, in JSON, agent and text output.
 */
final class SchemaOriginTest extends TestCase
{
    private const SPEC = 'schema-origin/front';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::configure(__DIR__ . '/../fixtures/specs');
        ValidationOutput::reset();
    }

    protected function tearDown(): void
    {
        ValidationOutput::reset();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function request_body_and_query_issues_name_their_declarations(): void
    {
        $result = (new OpenApiRequestValidator())->validate(
            self::SPEC,
            'POST',
            '/pets',
            ['limit' => '500'],
            [],
            DecodedBody::decodeJson('{"name":1}'),
            'application/json',
        );

        $this->assertSame(
            [
                'request.parameter.query' => ['schema-origin/front.json', '/components/schemas/Limit'],
                'request.body' => ['schema-origin/schemas/pet.json', ''],
            ],
            self::originsByCategory($result),
        );
    }

    #[Test]
    public function response_body_and_header_issues_name_their_declarations(): void
    {
        $result = $this->respond('{"animal":{"kind":"cat","meow":1},"note":2}');

        $origins = array_map(
            static fn(ValidationIssue $issue): ?array => $issue->schemaOrigin === null ? null : [$issue->schemaOrigin->file, $issue->schemaOrigin->pointer],
            $result->issues(),
        );
        // The subtype a discriminator routes to names itself, an inline
        // schema names nothing, and the header names its component.
        $this->assertSame(
            [
                ['schema-origin/front.json', '/components/schemas/Cat'],
                null,
                ['schema-origin/front.json', '/components/schemas/Limit'],
            ],
            $origins,
        );
    }

    #[Test]
    public function a_discriminator_subtype_outside_components_schemas_has_no_origin(): void
    {
        $result = $this->respond('{"animal":{"kind":"bird","wings":"two"}}', rate: '1');

        $this->assertCount(1, $result->issues());
        $this->assertNull($result->issues()[0]->schemaOrigin);
    }

    #[Test]
    public function json_agent_and_text_output_carry_the_origin(): void
    {
        $result = $this->respond('{"animal":{"kind":"cat","meow":1}}', rate: '1');
        $render = static fn(): string => FailureOutput::compose('Failed', $result, static fn(): string => 'curl');

        $document = json_decode(JsonValidationResultRenderer::render($result), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(
            ['file' => 'schema-origin/front.json', 'pointer' => '/components/schemas/Cat'],
            $document['issues'][0]['schema_origin'],
        );

        $this->assertStringContainsString(
            "[GSO212] [/animal/meow] The data (integer) must match the type: string (schema: schema-origin/front.json#/components/schemas/Cat)\n",
            $render(),
        );

        ValidationOutput::use(ValidationOutputFormat::Agent);
        $this->assertStringContainsString(
            ' schema=/properties/animal/allOf/1/then/properties/meow/type origin=schema-origin/front.json#/components/schemas/Cat actual=1 ',
            $render(),
        );
    }

    /** @return array<string, ?array{?string, string}> */
    private static function originsByCategory(OpenApiValidationResult $result): array
    {
        $origins = [];
        foreach ($result->issues() as $issue) {
            $origins[$issue->category] = $issue->schemaOrigin === null ? null : [$issue->schemaOrigin->file, $issue->schemaOrigin->pointer];
        }

        return $origins;
    }

    private function respond(string $body, string $rate = '500'): OpenApiValidationResult
    {
        return (new OpenApiResponseValidator())->validate(
            self::SPEC,
            'POST',
            '/pets',
            200,
            DecodedBody::decodeJson($body),
            'application/json',
            ['X-Rate' => $rate],
        );
    }
}
