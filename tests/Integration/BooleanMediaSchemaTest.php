<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_column;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function json_decode;
use function json_encode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class BooleanMediaSchemaTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    private string $directory;
    private OpenApiCoverageTracker $coverage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/gesso-boolean-' . uniqid('', true);
        mkdir($this->directory);
        OpenApiSpecLoader::reset();
        $this->coverage = new OpenApiCoverageTracker();
        OpenApiCoverageTracker::setCurrent($this->coverage);
    }

    protected function tearDown(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        foreach (glob($this->directory . '/*') ?: [] as $filename) {
            unlink($filename);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function provideBoolean_media_schemas_match_their_verdict_on_both_sidesCases(): iterable
    {
        foreach (['3.1.2', '3.2.1'] as $version) {
            foreach ([false, true] as $ref) {
                $name = $version . ($ref ? ' reference' : ' inline');
                yield $name . ' true' => [$version, true, $ref];
                yield $name . ' false' => [$version, false, $ref];
            }
        }
    }

    #[Test]
    #[DataProvider('provideBoolean_media_schemas_match_their_verdict_on_both_sidesCases')]
    public function boolean_media_schemas_match_their_verdict_on_both_sides(string $version, bool $schema, bool $ref): void
    {
        $spec = $this->spec($version, ['schema' => $ref ? ['$ref' => '#/components/schemas/Body'] : $schema]);
        if ($ref) {
            $spec['components']['schemas']['Body'] = $schema;
        }
        $this->checkDocument($spec);

        $this->assertSame(0, $this->coverage->computeCoverageOn('spec')['responseUnconstrained']);
        // Boolean roots bypass the converter-only comparison. Exercise
        // the pinned official cases here at the actual HTTP boundaries.
        $source = file_get_contents(__DIR__ . '/../../vendor/json-schema-org/json-schema-test-suite/tests/draft2020-12/boolean_schema.json');
        $this->assertIsString($source);
        $groups = json_decode($source, false, 512, JSON_THROW_ON_ERROR);
        $group = $groups[$schema ? 0 : 1];
        $this->assertSame($schema, $group->schema);
        foreach ($group->tests as $test) {
            foreach ($this->validateBoth(DecodedBody::fromJsonValue($test->data)) as $side => $result) {
                $this->assertSame($test->valid ? OpenApiValidationOutcome::Success : OpenApiValidationOutcome::Failure, $result->outcome(), $test->description . ' ' . $result->errorMessage());
                if (!$schema) {
                    $this->assertSame($side . '.body', $result->issues()[0]->category);
                    $this->assertSame('', $result->issues()[0]->instancePath);
                }
            }
        }
        $report = $this->coverage->computeCoverageOn('spec');
        $this->assertSame($schema ? 1 : 0, $report['responseCovered']);
        $this->assertSame($schema ? 0 : 1, $report['responseViolated']);
        $this->assertSame($schema ? 1 : 0, $report['responseUnconstrained']);

        $absent = (new OpenApiRequestValidator())->validateWithoutRecording('spec', 'POST', '/pets', [], [], DecodedBody::absent(), 'application/json');
        $this->assertSame(OpenApiValidationOutcome::Failure, $absent->outcome());
        $this->assertStringContainsString('required', $absent->errorMessage());
    }

    #[Test]
    public function a_boolean_item_schema_checks_each_record_and_reports_the_item_pointer(): void
    {
        foreach ([false, true] as $schema) {
            $spec = $this->spec('3.2.1', ['itemSchema' => $schema, 'schema' => true], 'application/jsonl');
            $this->checkDocument($spec);
            foreach ($this->validateBoth("1\nnull\n", 'application/jsonl') as $side => $result) {
                $this->assertSame($schema ? OpenApiValidationOutcome::Success : OpenApiValidationOutcome::Failure, $result->outcome(), $result->errorMessage());
                if (!$schema) {
                    $this->assertSame($side . '.body', $result->issues()[0]->category);
                    $this->assertSame('/0', $result->issues()[0]->instancePath);
                }
            }
        }
    }

    #[Test]
    public function schema_references_keep_sibling_constraints_and_respect_the_selected_dialect(): void
    {
        $schema = ['$ref' => '#/components/schemas/Body', 'type' => 'integer'];
        $spec = $this->spec('3.1.2', ['schema' => $schema]);
        $spec['components']['schemas']['Body'] = true;
        $this->checkDocument($spec);
        foreach ($this->validateBoth(DecodedBody::fromJsonValue('s')) as $result) {
            $this->assertSame('type', $result->issues()[0]->keyword);
        }
        $spec['jsonSchemaDialect'] = 'http://json-schema.org/draft-07/schema#';
        $this->checkDocument($spec);
        foreach ($this->validateBoth(DecodedBody::fromJsonValue('s')) as $result) {
            $this->assertTrue($result->isValid(), $result->errorMessage());
        }
    }

    #[Test]
    public function external_schema_roots_and_fragments_keep_the_entry_versions_rules(): void
    {
        file_put_contents($this->directory . '/schemas.json', '{"Accept":true,"Reject":false}');
        file_put_contents($this->directory . '/yes.json', 'true');
        file_put_contents($this->directory . '/no.yaml', "false\n");
        foreach (['./schemas.json#/Accept' => true, './schemas.json#/Reject' => false, './yes.json' => true, './no.yaml' => false] as $ref => $expected) {
            $this->checkDocument($this->spec('3.1.2', ['schema' => ['$ref' => $ref]]));
            foreach ($this->validateBoth(DecodedBody::fromJsonValue(null)) as $result) {
                $this->assertSame($expected ? OpenApiValidationOutcome::Success : OpenApiValidationOutcome::Failure, $result->outcome(), $ref);
            }
        }
    }

    #[Test]
    public function an_external_media_type_keeps_its_role_through_whole_document_and_fragment_references(): void
    {
        file_put_contents($this->directory . '/media.json', '{"$ref":"./types.json#/Json"}');
        file_put_contents($this->directory . '/types.json', '{"Json":{"schema":false}}');

        $this->checkDocument($this->spec('3.2.1', ['$ref' => './media.json']));
        foreach ($this->validateBoth(DecodedBody::fromJsonValue(null)) as $result) {
            $this->assertSame(OpenApiValidationOutcome::Failure, $result->outcome());
            $this->assertSame('not', $result->issues()[0]->keyword);
        }
    }

    #[Test]
    public function a_boolean_reference_is_not_a_response_object_or_a_version_three_zero_schema(): void
    {
        foreach (['3.0.3', '3.1.2', '3.2.1'] as $version) {
            $ref = ['$ref' => '#/components/schemas/Body'];
            $spec = $this->spec($version, ['schema' => $ref]);
            $spec['components']['schemas']['Body'] = true;
            if ($version !== '3.0.3') {
                $spec['paths']['/pets']['post']['responses']['200'] = $ref;
            }
            file_put_contents($this->directory . '/spec.json', json_encode($spec, JSON_THROW_ON_ERROR));
            OpenApiSpecLoader::configure($this->directory);

            try {
                OpenApiSpecLoader::load('spec');
                $this->fail('Expected a non-schema boolean target to fail resolution.');
            } catch (InvalidOpenApiSpecException $exception) {
                $this->assertSame(InvalidOpenApiSpecReason::NonObjectRefTarget, $exception->reason);
            }
        }
    }

    #[Test]
    public function a_cached_external_boolean_cannot_be_reused_as_a_response_object(): void
    {
        file_put_contents($this->directory . '/yes.json', 'true');
        $ref = ['$ref' => './yes.json'];
        $spec = $this->spec('3.2.1', ['schema' => $ref]);
        $spec['paths']['/pets']['post']['responses']['200'] = $ref;
        file_put_contents($this->directory . '/spec.json', json_encode($spec, JSON_THROW_ON_ERROR));
        OpenApiSpecLoader::configure($this->directory);
        $this->expectException(InvalidOpenApiSpecException::class);
        OpenApiSpecLoader::load('spec');
    }

    #[Test]
    public function parameter_and_header_media_share_boolean_schema_verdicts(): void
    {
        foreach ([true, false] as $accept) {
            foreach ([$accept, ['$ref' => '#/components/schemas/Body']] as $schema) {
                $spec = $this->spec('3.1.2', ['schema' => ['type' => 'integer']]);
                $spec['components']['schemas']['Body'] = $accept;
                $content = ['application/json' => ['schema' => $schema]];
                $spec['paths']['/pets']['post']['parameters'] = [['name' => 'q', 'in' => 'query', 'content' => $content]];
                $spec['paths']['/pets']['post']['responses']['200']['headers']['X-Value'] = ['content' => $content];
                $this->checkDocument($spec);
                $request = (new OpenApiRequestValidator())->validateWithoutRecording('spec', 'POST', '/pets', ['q' => '5'], [], DecodedBody::present(1), 'application/json');
                $response = (new OpenApiResponseValidator())->validateWithoutRecording('spec', 'POST', '/pets', 200, DecodedBody::present(1), 'application/json', ['X-Value' => '5']);
                foreach ([$request, $response] as $result) {
                    $this->assertSame($accept ? OpenApiValidationOutcome::Success : OpenApiValidationOutcome::Failure, $result->outcome(), $result->errorMessage());
                }
            }
        }
    }

    #[Test]
    public function a_boolean_schema_reference_cannot_turn_a_media_name_or_an_unsupported_slot_into_a_schema(): void
    {
        $ref = ['$ref' => '#/components/schemas/Reject'];
        $media = $this->spec('3.2.1', ['schema' => true]);
        $media['paths']['/pets']['post']['requestBody']['content']['schema'] = $ref;
        $parameter = $this->spec('3.1.2', ['schema' => true]);
        $parameter['paths']['/pets']['post']['parameters'] = [['name' => 'q', 'in' => 'query', 'schema' => $ref]];

        foreach ([$media, $parameter, $this->spec('3.1.2', ['itemSchema' => $ref], 'application/jsonl')] as $spec) {
            $spec['components']['schemas']['Reject'] = false;
            file_put_contents($this->directory . '/spec.json', json_encode($spec, JSON_THROW_ON_ERROR));
            OpenApiSpecLoader::configure($this->directory);

            try {
                OpenApiSpecLoader::load('spec');
                $this->fail('Object-only positions still reject a boolean reference.');
            } catch (InvalidOpenApiSpecException $exception) {
                $this->assertSame(InvalidOpenApiSpecReason::NonObjectRefTarget, $exception->reason);
            }
        }
    }

    #[Test]
    public function a_reusable_media_type_preserves_schema_shaped_examples_and_extensions(): void
    {
        $spec = $this->spec('3.2.1', ['$ref' => '#/components/mediaTypes/Json']);
        $literal = ['content' => ['application/json' => ['schema' => false]]];
        $spec['components']['mediaTypes']['Json'] = ['schema' => true, 'example' => $literal, 'x-data' => $literal];
        $this->checkDocument($spec);

        $operation = OpenApiSpecLoader::load('spec')['paths']['/pets']['post'];
        foreach ([$operation['requestBody'], $operation['responses'][200]] as $body) {
            $media = $body['content']['application/json'];
            $this->assertSame($literal, $media['example']);
            $this->assertSame($literal, $media['x-data']);
        }
        foreach ($this->validateBoth(DecodedBody::fromJsonValue(null)) as $result) {
            $this->assertTrue($result->isValid(), $result->errorMessage());
        }
    }

    #[Test]
    public function boolean_schema_support_does_not_hide_malformed_structural_nodes(): void
    {
        foreach ([
            ['3.0.3', ['schema' => true]],
            ['3.0.3', ['schema' => false]],
            ['3.1.2', ['schema' => 1]],
            ['3.2.1', ['schema' => 'false']],
            ['3.2.1', ['itemSchema' => null]],
            ['3.2.1', false],
        ] as [$version, $media]) {
            $this->checkDocument($this->spec($version, $media), malformed: true);
            foreach ($this->validateBoth(DecodedBody::fromJsonValue(5)) as $result) {
                $this->assertSame(OpenApiValidationOutcome::Failure, $result->outcome());
                $this->assertNull($result->issues()[0]->instancePath);
            }
        }
    }

    /**
     * @return array{request: OpenApiValidationResult, response: OpenApiValidationResult}
     */
    private function validateBoth(mixed $body, string $type = 'application/json'): array
    {
        return [
            'request' => (new OpenApiRequestValidator())->validate('spec', 'POST', '/pets', [], [], DecodedBody::fromLegacy($body), $type),
            'response' => (new OpenApiResponseValidator(strictRequiredTracker: new StrictRequiredTracker()))->validate('spec', 'POST', '/pets', 200, DecodedBody::fromLegacy($body), $type),
        ];
    }

    /** @return array<string, mixed> */
    private function spec(string $version, mixed $media, string $type = 'application/json'): array
    {
        $content = [$type => $media];

        return [
            'openapi' => $version,
            'info' => ['title' => 'Boolean schemas', 'version' => '1'],
            'paths' => ['/pets' => ['post' => [
                'requestBody' => ['required' => true, 'content' => $content],
                'responses' => ['200' => ['description' => 'ok', 'content' => $content]],
            ]]],
        ];
    }

    /** @param array<string, mixed> $spec */
    private function checkDocument(array $spec, bool $malformed = false): void
    {
        $file = $this->directory . '/spec.json';
        file_put_contents($file, json_encode($spec, JSON_THROW_ON_ERROR));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });
        $exit = $command->run(['specs' => [$file], 'format' => 'json']);
        $report = self::assertMatchesPublishedSchema('doctor', $output);
        $this->assertSame($malformed ? DoctorCommand::EXIT_DIAGNOSTIC_FAILURE : DoctorCommand::EXIT_OK, $exit, $output);
        if ($malformed) {
            $this->assertContains('GSO306', array_column($report['issues'], 'code'));
        } else {
            $this->assertSame([], $report['issues']);
        }
        OpenApiSpecLoader::configure($this->directory);
    }
}
