<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_column;
use function array_keys;
use function array_map;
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

class CoverageGateCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const CALLBACK = '#/paths/~1subscribe/post/callbacks/onData/{$request.query.url}';
    private string $workDir;
    private string $stdout = '';
    private string $stderr = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/gesso-coverage-gate-' . uniqid('', true);
        mkdir($this->workDir);
        OpenApiSpecLoader::reset();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workDir . '/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->workDir);
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::resetCurrent();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, ?string, array<string, mixed>}> */
    public static function provideChanging_only_the_interpretation_requires_validated_coverageCases(): iterable
    {
        yield 'nullable follows the OAS family' => ['3.0.3', null, ['type' => 'string', 'nullable' => true]];
        yield 'prefixItems follows the inherited dialect' => ['3.1.0', 'http://json-schema.org/draft-07/schema#', ['type' => 'array', 'prefixItems' => [['type' => 'integer']]]];
    }

    /** @return iterable<string, array{string, int, mixed, bool}> */
    public static function provideThe_opt_in_check_needs_the_changed_declaration_itself_selectedCases(): iterable
    {
        // Issue #1013's runs: 200 integer, 2XX object, default string.
        yield '200 reaches a changed default' => ['default', 200, 1, false];
        yield '201 reaches a changed default through 2XX' => ['default', 201, ['id' => 3], false];
        yield '403 selects the changed default' => ['default', 403, 'denied', true];
        yield 'a changed exact code wins over its range' => ['200', 200, 1, true];
        yield 'a changed range reached only through its exact code' => ['2XX', 200, 1, false];
        yield 'a changed range selected by an unlisted status' => ['2XX', 201, ['id' => 3], true];
    }

    /** @return iterable<string, array{list<array<string, mixed>>, array<string, mixed>, bool}> the entries of the union and the discriminator beside it */
    public static function provideThe_component_name_of_a_union_entry_counts_only_beside_a_discriminatorCases(): iterable
    {
        $cat = ['type' => 'object', 'required' => ['kind', 'lives'], 'properties' => ['kind' => ['type' => 'string'], 'lives' => ['type' => 'integer']]];
        $feline = ['$ref' => '#/components/schemas/Feline'];

        yield 'renamed' => [[$feline, ['$ref' => '#/components/schemas/Dog']], [], false];
        yield 'moved out of components' => [[$cat, ['$ref' => '#/components/schemas/Dog']], [], false];
        yield 'another schema' => [[['type' => 'object'], ['$ref' => '#/components/schemas/Dog']], [], true];
        yield 'renamed beside a discriminator' => [[$feline, ['$ref' => '#/components/schemas/Dog']], ['discriminator' => ['propertyName' => 'kind']], true];
        yield 'moved out beside a discriminator' => [[$cat, ['$ref' => '#/components/schemas/Dog']], ['discriminator' => ['propertyName' => 'kind']], true];
    }

    #[Test]
    public function parses_every_supported_flag(): void
    {
        $this->assertSame(
            [
                'invalid_options' => [],
                'base_spec' => 'base.json',
                'spec' => 'openapi.json',
                'coverage' => 'build/coverage.json',
                'spec_name' => 'front',
                'format' => 'markdown',
                'output_file' => 'build/gate.json',
                'config' => 'gesso.php',
                'require_direct_validation' => true,
            ],
            CoverageGateCommand::parseArgv([
                '--base-spec=base.json',
                '--spec=openapi.json',
                '--coverage=build/coverage.json',
                '--spec-name=front',
                '--format=markdown',
                '--output-file=build/gate.json',
                '--config=gesso.php',
                '--require-direct-validation',
            ]),
        );
    }

    #[Test]
    public function an_unchanged_spec_reports_no_change_and_exits_zero(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->baseSpec());
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertSame("[Gesso] No operation changed against the base spec.\n", $this->stdout);
    }

    #[Test]
    public function a_ref_rewrite_that_resolves_to_the_same_tree_is_unchanged(): void
    {
        $spec = $this->baseSpec();
        $spec['components'] = ['schemas' => ['Pet' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]]];
        $spec['paths']['/pets/{id}']['put']['responses']['200']['content']['application/json']['schema']
            = ['$ref' => '#/components/schemas/Pet'];

        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertSame("[Gesso] No operation changed against the base spec.\n", $this->stdout);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array<string, mixed> $discriminator
     */
    #[Test]
    #[DataProvider('provideThe_component_name_of_a_union_entry_counts_only_beside_a_discriminatorCases')]
    public function the_component_name_of_a_union_entry_counts_only_beside_a_discriminator(array $entries, array $discriminator, bool $changed): void
    {
        $cat = ['type' => 'object', 'required' => ['kind', 'lives'], 'properties' => ['kind' => ['type' => 'string'], 'lives' => ['type' => 'integer']]];
        $schemas = ['Cat' => $cat, 'Feline' => $cat, 'Dog' => ['type' => 'object', 'required' => ['kind', 'bark']]];
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $spec = $this->baseSpec();
            $spec['components'] = ['schemas' => $schemas];
            $schema = &$spec['paths']['/pets/{id}']['put']['responses']['200']['content']['application/json']['schema'];
            $schema = [$keyword => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']]] + $discriminator;
            $this->writeSpec('base.json', $spec);
            $schema = [$keyword => $entries] + $discriminator;
            $this->writeSpec('openapi.json', $spec);
            unset($schema);
            $this->writeCoverage([]);

            $this->assertSame($changed ? CoverageGateCommand::EXIT_UNCOVERED_CHANGE : CoverageGateCommand::EXIT_OK, $this->gate(), $keyword . ' ' . $this->stdout);
        }
    }

    #[Test]
    public function a_component_name_that_moves_to_another_union_entry_is_a_change_beside_a_discriminator(): void
    {
        $cat = ['type' => 'object', 'required' => ['lives']];
        $dog = ['type' => 'object', 'required' => ['bark']];
        $pet = ['$ref' => '#/components/schemas/Pet'];
        foreach (['base.json' => [$cat, [$pet, $dog]], 'openapi.json' => [$dog, [$cat, $pet]]] as $file => [$named, $entries]) {
            $spec = $this->baseSpec();
            $spec['components'] = ['schemas' => ['Pet' => $named]];
            $spec['paths']['/pets/{id}']['put']['responses']['200']['content']['application/json']['schema']
                = ['oneOf' => $entries, 'discriminator' => ['propertyName' => 'kind']];
            $this->writeSpec($file, $spec);
        }
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(), $this->stdout);
    }

    #[Test]
    public function a_recursive_schema_compares_by_its_shape(): void
    {
        $spec = static function (array $properties, string $name): array {
            $node = ['$ref' => '#/components/schemas/' . $name];

            return self::recursiveSpec([$name => [
                'type' => 'object',
                'properties' => array_map(static fn(mixed $property): mixed => $property === 'node' ? $node : $property, $properties),
                'x-related' => ['schema' => $node],
            ]], $name);
        };

        // Another file name, component name and property order.
        $this->writeSpec('base.json', $spec(['name' => ['type' => 'string'], 'left' => 'node', 'right' => 'node'], 'Tree'));
        $this->writeSpec('openapi.json', $spec(['right' => 'node', 'left' => 'node', 'name' => ['type' => 'string']], 'Node'));
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate(), $this->stdout);

        $this->writeSpec('openapi.json', $spec(['name' => ['type' => 'integer'], 'left' => 'node', 'right' => 'node'], 'Tree'));
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
    }

    #[Test]
    public function moving_a_schema_that_leads_to_a_recursive_one_is_no_change(): void
    {
        $node = ['$ref' => '#/components/schemas/Node'];
        $page = ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => $node], 'first' => ['oneOf' => [$node, ['type' => 'string']]]]];
        $schemas = ['Node' => ['type' => 'object', 'properties' => ['owner' => ['$ref' => '#/components/schemas/Owner']]], 'Owner' => ['type' => 'object', 'properties' => ['nodes' => ['type' => 'array', 'items' => $node]]]];
        $inline = self::recursiveSpec($schemas, 'Node');
        $inline['paths']['/tree']['get']['responses']['200']['content']['application/json']['schema'] = $page;
        $this->writeSpec('base.json', $inline);
        $this->writeSpec('openapi.json', self::recursiveSpec($schemas + ['Page' => $page], 'Page'));
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate(), $this->stdout);

        $schemas['Owner']['properties']['nodes']['maxItems'] = 9;
        $this->writeSpec('openapi.json', self::recursiveSpec($schemas + ['Page' => $page], 'Page'));
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
    }

    #[Test]
    public function splitting_a_recursive_schema_into_files_is_no_change(): void
    {
        $tree = static fn(string $ref, string $type): array => ['type' => 'object', 'properties' => ['name' => ['type' => $type], 'children' => ['type' => 'array', 'items' => ['$ref' => $ref]]]];
        $this->writeSpec('base.json', self::recursiveSpec(['Tree' => $tree('#/components/schemas/Tree', 'string')], 'Tree'));
        // The component is only a name for the file now, and the file refers back to the component.
        $this->writeSpec('openapi.json', self::recursiveSpec(['Tree' => ['$ref' => 'tree.json']], 'Tree'));
        $this->writeSpec('tree.json', $tree('openapi.json#/components/schemas/Tree', 'string'));
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate(), $this->stdout);

        $this->writeSpec('tree.json', $tree('openapi.json#/components/schemas/Tree', 'integer'));
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
    }

    #[Test]
    public function a_change_behind_many_recursive_schemas_is_reported(): void
    {
        $spec = static function (string $type): array {
            $schemas = [];
            for ($i = 0; $i < 600; $i++) {
                $schemas["S{$i}"] = ['type' => 'object', 'properties' => [
                    'next' => ['$ref' => '#/components/schemas/S' . ($i + 1) % 600],
                    'value' => ['type' => $i === 599 ? $type : 'string'],
                ]];
            }

            return self::recursiveSpec($schemas, 'S0');
        };
        $this->writeSpec('base.json', $spec('string'));
        $this->writeSpec('openapi.json', $spec('integer'));
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
    }

    #[Test]
    public function adding_a_responses_object_extension_is_not_a_changed_response(): void
    {
        // Issue #493: `x-` keys on a Responses Object are specification
        // extensions, not declared responses, so they can never be covered.
        $spec = $this->baseSpec();
        $spec['paths']['/pets/{id}']['put']['responses']['x-doc'] = ['owner' => 'platform-team'];
        $spec['paths']['/pets/{id}']['put']['responses']['x-owner'] = 'platform-team';

        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertSame("[Gesso] No operation changed against the base spec.\n", $this->stdout);
    }

    #[Test]
    public function a_change_beside_binary_example_data_is_reported(): void
    {
        $spec = static fn(string $type): string => <<<YAML
            openapi: 3.0.3
            info: {title: t, version: '1'}
            paths:
              /files:
                get:
                  responses:
                    '200':
                      description: ok
                      content:
                        application/json:
                          schema: {type: {$type}}
                          example: !!binary /w==
            YAML;
        $gate = fn(): int => $this->gate(spec: $this->workDir . '/openapi.yaml', baseSpec: $this->workDir . '/base.yaml');
        file_put_contents($this->workDir . '/base.yaml', $spec('string'));
        file_put_contents($this->workDir . '/openapi.yaml', $spec('string'));
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $gate());

        file_put_contents($this->workDir . '/openapi.yaml', $spec('integer'));
        OpenApiSpecLoader::reset();
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $gate());
        $this->assertStringContainsString('200 application/json    UNCOVERED', $this->stdout);
    }

    #[Test]
    public function an_uncovered_added_response_fails_the_gate(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([
            $this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'validated']]),
            $this->endpoint('DELETE', '/pets/{id}', [['204', '*', 'uncovered']]),
        ]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('[Gesso] 2 operations changed against the base spec:', $this->stdout);
        $this->assertStringContainsString('  PUT /pets/{id}', $this->stdout);
        $this->assertStringContainsString('200 application/json    covered', $this->stdout);
        $this->assertStringContainsString('204 (no content)        UNCOVERED', $this->stdout);
        $this->assertStringContainsString('GET /legacy    removed from the spec (not testable)', $this->stdout);
        $this->assertStringContainsString('1 changed response is not covered by any test.', $this->stdout);
    }

    #[Test]
    public function a_fully_covered_change_passes_the_gate(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([
            $this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'validated']]),
            $this->endpoint('DELETE', '/pets/{id}', [['204', '*', 'validated']]),
        ]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertStringContainsString('All changed responses are covered.', $this->stdout);
    }

    /** @param array<string, mixed> $schema */
    #[Test]
    #[DataProvider('provideChanging_only_the_interpretation_requires_validated_coverageCases')]
    public function changing_only_the_interpretation_requires_validated_coverage(string $version, ?string $dialect, array $schema): void
    {
        $spec = $this->baseSpec();
        $spec['openapi'] = '3.1.0';
        $spec['paths'] = ['/pets' => ['get' => ['responses' => ['200' => [
            'description' => 'ok',
            'content' => ['application/json' => ['schema' => $schema]],
        ]]]]];
        $base = $spec;
        $base['openapi'] = $version;
        if ($dialect !== null) {
            $base['jsonSchemaDialect'] = $dialect;
        }
        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate('json'));
        $this->assertStringContainsString('GSO401', $this->stdout);
        $this->writeCoverage([$this->endpoint('GET', '/pets', [['200', 'application/json', 'validated']])]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertStringContainsString('All changed responses are covered.', $this->stdout);
    }

    #[Test]
    public function a_default_dialect_change_only_affects_media_inheriting_it(): void
    {
        $spec = $this->baseSpec();
        $spec['openapi'] = '3.2.0';
        $spec['paths']['/legacy']['get']['responses']['200']['content'] = [
            'application/json' => ['schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'object'], 'example' => ['schema' => ['type' => 'string']]],
            'application/jsonl' => ['itemSchema' => ['type' => 'string']],
        ];
        unset($spec['paths']['/pets/{id}']);
        $this->writeSpec('base.json', $spec + ['jsonSchemaDialect' => 'http://json-schema.org/draft-07/schema#']);
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('200 application/jsonl', $this->stdout);
        $this->writeCoverage([$this->endpoint('GET', '/legacy', [['200', 'application/jsonl', 'validated']])]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
    }

    #[Test]
    public function a_request_only_dialect_change_puts_its_responses_in_scope(): void
    {
        $spec = $this->baseSpec();
        $spec['openapi'] = '3.1.0';
        $spec['paths'] = ['/pets' => ['post' => [
            'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'array']]]],
            'responses' => ['204' => ['description' => 'ok']],
        ]]];
        $this->writeSpec('base.json', $spec + ['jsonSchemaDialect' => 'http://json-schema.org/draft-07/schema#']);
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('POST /pets', $this->stdout);
    }

    #[Test]
    public function parameter_and_response_header_dialects_only_affect_their_own_scope(): void
    {
        $spec = $this->baseSpec();
        $spec['openapi'] = '3.1.0';
        unset($spec['paths']['/pets/{id}']['put']['responses']['200']['content']);
        $spec['paths']['/legacy']['get']['responses']['200']['headers'] = [
            'X-Version' => ['content' => ['text/plain' => ['schema' => ['type' => 'integer']]]],
        ];
        $spec['paths']['/legacy']['get']['responses']['204'] = ['description' => 'ok'];
        $this->writeSpec('base.json', $spec + ['jsonSchemaDialect' => 'http://json-schema.org/draft-07/schema#']);
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('PUT /pets/{id}', $this->stdout);
        $this->assertStringContainsString('GET /legacy', $this->stdout);
        $this->assertStringNotContainsString('204', $this->stdout);
    }

    #[Test]
    public function equivalent_dialects_and_patch_versions_do_not_widen_scope(): void
    {
        $spec = $this->baseSpec();
        $spec['openapi'] = '3.1.0';
        $spec['jsonSchemaDialect'] = 'http://json-schema.org/draft-07/schema#';
        $spec['paths']['/pets/{id}']['put']['parameters'][0]['schema']['$schema'] = 'https://spec.openapis.org/oas/3.1/dialect/base';
        $this->writeSpec('base.json', $spec);
        $spec['openapi'] = '3.1.1';
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());

        $spec['info']['version'] = '2';
        $spec['jsonSchemaDialect'] = 'https://json-schema.org/draft/07/schema';
        $spec['paths']['/pets/{id}']['put']['parameters'][0]['schema']['$schema'] = 'https://json-schema.org/draft/2020-12/schema';
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
    }

    #[Test]
    public function nested_dialect_aliases_do_not_change_coverage_but_example_data_does(): void
    {
        $spec = $this->baseSpec();
        $spec['openapi'] = '3.1.0';
        $child = ['$id' => 'https://example.test/sub', '$schema' => 'http://json-schema.org/draft-07/schema#', 'type' => 'string'];
        $media = ['schema' => ['properties' => ['child' => $child]], 'example' => ['child' => $child]];
        $spec['paths']['/legacy']['get']['responses']['200']['content']['application/json'] = $media;
        $this->writeSpec('base.json', $spec);
        $media['schema']['properties']['child']['$schema'] = 'https://json-schema.org/draft/07/schema';
        $spec['paths']['/legacy']['get']['responses']['200']['content']['application/json'] = $media;
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());

        $media['example']['child']['$schema'] = 'https://json-schema.org/draft/07/schema';
        $spec['paths']['/legacy']['get']['responses']['200']['content']['application/json'] = $media;
        $this->writeSpec('openapi.json', $spec);
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
    }

    #[Test]
    public function a_callback_dialect_alias_does_not_put_the_parent_in_scope(): void
    {
        $spec = $this->callbackSpec();
        $spec['paths']['/subscribe']['post']['callbacks']['onData']['{$request.query.url}']['post']['responses']['200']['content']['application/json']['schema'] = [
            '$schema' => 'http://json-schema.org/draft-07/schema#', 'type' => 'string',
        ];
        $this->writeSpec('base.json', $spec);
        $spec['paths']['/subscribe']['post']['callbacks']['onData']['{$request.query.url}']['post']['responses']['200']['content']['application/json']['schema']['$schema'] = 'https://json-schema.org/draft/07/schema';
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([]);
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
    }

    #[Test]
    public function a_changed_request_body_puts_untouched_responses_in_scope(): void
    {
        $spec = $this->baseSpec();
        $spec['paths']['/pets/{id}']['put']['requestBody'] = [
            'content' => ['application/json' => ['schema' => ['type' => 'object']]],
        ];

        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $spec);
        $this->writeCoverage([$this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'uncovered']])]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('200 application/json    UNCOVERED', $this->stdout);
    }

    #[Test]
    public function a_request_only_change_says_every_response_is_in_scope_for_the_request(): void
    {
        $base = $this->baseSpec();
        $base['paths']['/pets/{id}']['put']['responses']['404'] = ['description' => 'missing'];
        $head = $base;
        $head['paths']['/pets/{id}']['put']['parameters'][0]['schema'] = ['type' => 'string'];
        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([$this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'validated']])]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate('json'));
        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertSame(
            [['200', 'request'], ['404', 'request']],
            array_map(static fn(array $r): array => [$r['status'], $r['scope']], $report['operations'][0]['responses']),
        );

        $this->gate('markdown');
        $this->assertStringContainsString('| `PUT /pets/{id}` | changed (request) | `200 application/json` | covered |', $this->stdout);
        $this->assertStringContainsString('| `PUT /pets/{id}` | changed (request) | `404 (no content)` | UNCOVERED', $this->stdout);

        $this->gate();
        $this->assertStringContainsString('200 application/json    covered (request change)', $this->stdout);
        $this->assertStringContainsString('404 (no content)        UNCOVERED [GSO401] (request change)', $this->stdout);
    }

    #[Test]
    public function a_response_that_changed_with_its_request_is_in_scope_for_itself(): void
    {
        $base = $this->baseSpec();
        $base['paths']['/pets/{id}']['put']['responses']['404'] = ['description' => 'missing'];
        $head = $base;
        $head['paths']['/pets/{id}']['put']['parameters'][0]['schema'] = ['type' => 'string'];
        $head['paths']['/pets/{id}']['put']['responses']['404']['description'] = 'gone';
        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([]);

        $this->gate('json');
        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertSame(
            [['200', 'request'], ['404', 'response']],
            array_map(static fn(array $r): array => [$r['status'], $r['scope']], $report['operations'][0]['responses']),
        );
    }

    #[Test]
    public function a_change_to_one_response_says_only_that_response_is_in_scope_for_itself(): void
    {
        $base = $this->baseSpec();
        $base['paths']['/pets/{id}']['put']['responses']['404'] = ['description' => 'missing'];
        $head = $base;
        $head['paths']['/pets/{id}']['put']['responses']['404']['headers'] = ['X-Trace' => ['schema' => ['type' => 'string']]];
        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate('json'));
        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertSame(
            [['404', 'response']],
            array_map(static fn(array $r): array => [$r['status'], $r['scope']], $report['operations'][0]['responses']),
        );

        $this->gate('markdown');
        $this->assertStringContainsString('| `PUT /pets/{id}` | changed | `404 (no content)` | UNCOVERED', $this->stdout);

        $this->gate();
        $this->assertStringContainsString("404 (no content)    UNCOVERED [GSO401]\n", $this->stdout);
    }

    #[Test]
    public function a_path_level_parameter_change_puts_the_operation_in_scope(): void
    {
        $base = $this->baseSpec();
        $base['paths']['/pets/{id}']['parameters'] = [
            ['name' => 'trace', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']],
        ];
        $head = $base;
        $head['paths']['/pets/{id}']['parameters'][0]['required'] = true;

        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([$this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'uncovered']])]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('  PUT /pets/{id}', $this->stdout);
        $this->assertStringContainsString('200 application/json    UNCOVERED', $this->stdout);
    }

    #[Test]
    public function an_overridden_path_level_parameter_change_is_not_a_change(): void
    {
        $base = $this->baseSpec();
        $base['paths']['/pets/{id}']['parameters'] = [
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
        ];
        // The operation redeclares the same (in, name), so the Path Item entry
        // never reaches the request validator.
        $base['paths']['/pets/{id}']['put']['parameters'] = [
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
        ];
        $head = $base;
        $head['paths']['/pets/{id}']['parameters'][0]['schema'] = ['type' => 'number', 'format' => 'double'];

        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([]);

        // GET /legacy has no parameters at all, so nothing changes anywhere.
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertSame("[Gesso] No operation changed against the base spec.\n", $this->stdout);
    }

    #[Test]
    public function a_root_server_change_puts_every_inheriting_operation_in_scope(): void
    {
        $base = $this->baseSpec();
        $base['servers'] = [['url' => 'https://api.example.com/v1']];
        $head = $base;
        $head['servers'][0]['url'] = 'https://api.example.com/v2';

        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([$this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'uncovered']])]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('  PUT /pets/{id}', $this->stdout);
        $this->assertStringContainsString('  GET /legacy', $this->stdout);
    }

    #[Test]
    public function an_operation_level_servers_override_shields_it_from_a_path_item_change(): void
    {
        $base = $this->baseSpec();
        $base['paths']['/pets/{id}']['servers'] = [['url' => 'https://pets.example.com']];
        // servers is override-not-merge, so the Path Item entry never applies
        // to this operation.
        $base['paths']['/pets/{id}']['put']['servers'] = [['url' => 'https://writes.example.com']];
        $head = $base;
        $head['paths']['/pets/{id}']['servers'][0]['url'] = 'https://pets2.example.com';

        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertSame("[Gesso] No operation changed against the base spec.\n", $this->stdout);
    }

    #[Test]
    public function a_security_scheme_definition_change_puts_the_operation_in_scope(): void
    {
        $base = $this->baseSpec();
        $base['security'] = [['ApiKey' => []]];
        $base['components'] = ['securitySchemes' => ['ApiKey' => ['type' => 'apiKey', 'name' => 'X-Key', 'in' => 'header']]];
        $head = $base;
        $head['components']['securitySchemes']['ApiKey']['in'] = 'query';

        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([$this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'uncovered']])]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('  PUT /pets/{id}', $this->stdout);
    }

    #[Test]
    public function an_operation_level_security_override_shields_it_from_a_root_change(): void
    {
        $base = $this->baseSpec();
        $base['security'] = [['ApiKey' => []]];
        $base['components'] = ['securitySchemes' => [
            'ApiKey' => ['type' => 'apiKey', 'name' => 'X-Key', 'in' => 'header'],
            'Basic' => ['type' => 'http', 'scheme' => 'basic'],
        ]];
        $base['paths']['/pets/{id}']['put']['security'] = [['Basic' => []]];
        $head = $base;
        $head['components']['securitySchemes']['ApiKey']['in'] = 'query';

        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([]);

        // Only GET /legacy inherits the root requirement, so PUT stays out.
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('  GET /legacy', $this->stdout);
        $this->assertStringNotContainsString('  PUT /pets/{id}', $this->stdout);
    }

    #[Test]
    public function methods_the_coverage_tracker_never_records_are_out_of_scope(): void
    {
        $head = $this->baseSpec();
        // HEAD / OPTIONS / TRACE never reach a coverage document, so gating
        // them would demand coverage no report can show.
        $head['paths']['/pets/{id}']['head'] = ['responses' => ['200' => ['description' => 'ok']]];
        $head['paths']['/pets/{id}']['options'] = ['responses' => ['204' => ['description' => 'no content']]];

        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertSame("[Gesso] No operation changed against the base spec.\n", $this->stdout);
    }

    #[Test]
    public function a_deleted_response_is_reported_but_does_not_fail_the_gate(): void
    {
        $base = $this->baseSpec();
        $base['paths']['/pets/{id}']['put']['responses']['404'] = [
            'description' => 'missing',
            'content' => ['application/json' => ['schema' => ['type' => 'object']]],
        ];

        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $this->baseSpec());
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertStringContainsString('[Gesso] 1 operation changed against the base spec:', $this->stdout);
        $this->assertStringContainsString('404 application/json    removed (not testable)', $this->stdout);
    }

    #[Test]
    public function a_response_the_coverage_document_never_saw_counts_as_uncovered(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([$this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'validated']])]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('204 (no content)        UNCOVERED', $this->stdout);
    }

    #[Test]
    public function a_skipped_response_does_not_satisfy_the_gate(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([
            $this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'validated']]),
            $this->endpoint('DELETE', '/pets/{id}', [['204', '*', 'skipped']]),
        ]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('204 (no content)        SKIPPED', $this->stdout);
    }

    #[Test]
    #[DataProvider('provideThe_opt_in_check_needs_the_changed_declaration_itself_selectedCases')]
    public function the_opt_in_check_needs_the_changed_declaration_itself_selected(string $changedKey, int $status, mixed $body, bool $passes): void
    {
        $this->writeFallbackSpecs($changedKey);
        $this->writeValidatedCoverage([[$status, DecodedBody::present($body), 'application/json']]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertSame(
            "[Gesso] 1 operation changed against the base spec:\n\n  GET /pets\n    {$changedKey} application/json    covered\n\nAll changed responses are covered.\n",
            $this->stdout,
            'off by default, the gate output is what it was before the check existed',
        );

        $this->assertSame($passes ? CoverageGateCommand::EXIT_OK : CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireDirect: true));
        if ($passes) {
            $this->assertStringNotContainsString('GSO411', $this->stdout);
        } else {
            $this->assertStringContainsString("{$changedKey} application/json    covered, NOT DIRECT [GSO411]", $this->stdout);
            $this->assertStringContainsString('1 changed response has no direct validation on record.', $this->stdout);
        }
    }

    #[Test]
    public function a_wildcard_media_type_is_direct_when_the_validator_selected_it(): void
    {
        // A wildcard with a schema is skipped (no JSON Schema to run), so the
        // validated wildcard row is one without a schema.
        $content = ['application/json' => ['schema' => ['type' => 'integer']], 'application/*' => ['example' => 'after']];
        $base = $content;
        $base['application/*']['example'] = 'before';
        $this->writeOperationSpecs(['200' => ['description' => 'ok', 'content' => $base]], ['200' => ['description' => 'ok', 'content' => $content]]);
        $this->writeValidatedCoverage([[200, DecodedBody::present('<pet/>'), 'application/xml']]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate(requireDirect: true));
        $this->assertStringContainsString('200 application/*    covered', $this->stdout);
    }

    #[Test]
    public function a_response_without_content_is_direct_when_its_status_was_selected(): void
    {
        $this->writeOperationSpecs(['204' => ['description' => 'before']], ['204' => ['description' => 'after']]);
        $this->writeValidatedCoverage([[204, DecodedBody::absent(), null]]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate(requireDirect: true));
        $this->assertStringContainsString('204 (no content)    covered', $this->stdout);
    }

    #[Test]
    public function a_violated_response_fails_the_gate(): void
    {
        $this->writeFallbackSpecs('200');
        $this->writeValidatedCoverage([[200, DecodedBody::present('not an integer'), 'application/json']]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('200 application/json    VIOLATED [GSO401]', $this->stdout);
    }

    #[Test]
    public function a_missing_body_is_a_violation(): void
    {
        $this->writeFallbackSpecs('200');
        $this->writeValidatedCoverage([[200, DecodedBody::absent(), 'application/json']]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireDirect: true));
        $this->assertStringContainsString('200 application/json    VIOLATED [GSO401]', $this->stdout);
    }

    #[Test]
    public function an_undeclared_content_type_alone_does_not_cover_the_response(): void
    {
        $this->writeFallbackSpecs('200');
        $this->writeValidatedCoverage([[200, DecodedBody::present('<p>hi</p>'), 'text/html']]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('200 application/json    VIOLATED [GSO401]', $this->stdout);
    }

    #[Test]
    public function a_skip_alone_stays_uncovered_and_a_validation_elsewhere_is_not_direct(): void
    {
        $this->writeFallbackSpecs('default');
        $this->writeValidatedCoverage([[503, DecodedBody::present('down'), 'application/json']], ['5\d\d']);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireDirect: true));
        $this->assertStringContainsString('default application/json    SKIPPED [GSO401]', $this->stdout);

        $this->writeValidatedCoverage([[503, DecodedBody::present('down'), 'application/json'], [200, DecodedBody::present(1), 'application/json']], ['5\d\d']);
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireDirect: true));
        $this->assertStringContainsString('default application/json    covered, NOT DIRECT [GSO411]', $this->stdout);
    }

    #[Test]
    public function json_format_counts_indirect_responses_apart_from_uncovered_ones(): void
    {
        $this->writeFallbackSpecs('default');
        $head = json_decode((string) file_get_contents($this->workDir . '/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $head['paths']['/pets']['get']['responses']['404'] = ['description' => 'missing'];
        $this->writeSpec('openapi.json', $head);
        $this->writeValidatedCoverage([[200, DecodedBody::present(1), 'application/json']]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate('json'));
        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertFalse($report['require_direct_validation']);
        $this->assertSame(['operations' => 1, 'uncovered' => 1, 'not_directly_validated' => 0], $report['summary']);
        $this->assertSame(['GSO401', null], array_column($report['operations'][0]['responses'], 'code'));
        $this->assertSame([false, false], array_column($report['operations'][0]['responses'], 'directly_validated'));

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate('json', requireDirect: true));
        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertTrue($report['require_direct_validation']);
        $this->assertSame(['operations' => 1, 'uncovered' => 1, 'not_directly_validated' => 1], $report['summary']);
        $row = $report['operations'][0]['responses'][1];
        $this->assertSame(['default', 'validated', true, 'GSO411'], [$row['status'], $row['state'], $row['covered'], $row['code']]);
        $this->assertStringEndsWith('#gso411', (string) $row['docs_url']);

        $this->gate('markdown', requireDirect: true);
        $this->assertStringContainsString('**1 changed response is not covered by any test.**', $this->stdout);
        $this->assertStringContainsString('**1 changed response has no direct validation on record.**', $this->stdout);
        $this->assertStringContainsString('| `GET /pets` | changed | `default application/json` | covered, NOT DIRECT ([GSO411](', $this->stdout);
    }

    #[Test]
    public function a_report_without_direct_validation_fails_the_opt_in_check(): void
    {
        $this->writeFallbackSpecs('default');
        $this->writeCoverage([$this->endpoint('GET', '/pets', [['default', 'application/json', 'validated']])]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate('json'));
        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertNull($report['operations'][0]['responses'][0]['directly_validated']);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireDirect: true));
        $this->assertStringContainsString('default application/json    covered, NOT DIRECT [GSO411]', $this->stdout);
        $this->assertStringContainsString("The coverage document does not record direct validation; rebuild it with this version of Gesso.\n", $this->stdout);

        $this->gate('json', requireDirect: true);
        $row = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout)['operations'][0]['responses'][0];
        $this->assertSame(['GSO411', null], [$row['code'], $row['directly_validated']]);

        $this->gate('markdown', requireDirect: true);
        $this->assertStringContainsString("The coverage document does not record direct validation; rebuild it with this version of Gesso.\n", $this->stdout);
    }

    #[Test]
    public function a_non_boolean_direct_validation_does_not_satisfy_the_opt_in_check(): void
    {
        $this->writeFallbackSpecs('default');
        $endpoint = $this->endpoint('GET', '/pets', [['default', 'application/json', 'validated']]);
        $endpoint['responses'][0]['directly_validated'] = 'true';
        $this->writeCoverage([$endpoint]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireDirect: true));
        $this->assertStringContainsString('NOT DIRECT [GSO411]', $this->stdout);
    }

    #[Test]
    public function the_opt_in_check_ignores_request_scope_and_removed_responses(): void
    {
        $base = $this->baseSpec();
        $base['paths']['/pets/{id}']['put']['responses']['404'] = ['description' => 'missing'];
        $head = $this->baseSpec();
        $head['paths']['/pets/{id}']['put']['parameters'][0]['schema'] = ['type' => 'string'];
        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([$this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'validated']])]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate('json', requireDirect: true));
        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertSame(
            [['200', 'request', null, null], ['404', 'response', null, null]],
            array_map(static fn(array $r): array => [$r['status'], $r['scope'], $r['code'], $r['directly_validated']], $report['operations'][0]['responses']),
        );
        $this->assertSame(0, $report['summary']['not_directly_validated']);
    }

    #[Test]
    public function an_added_operation_needs_every_response_selected(): void
    {
        $head = $this->fallbackResponses();
        $this->writeSpec('base.json', ['openapi' => '3.1.0', 'info' => ['title' => 'Pets', 'version' => '1.0.0'], 'paths' => []]);
        $this->writeSpec('openapi.json', ['openapi' => '3.1.0', 'info' => ['title' => 'Pets', 'version' => '1.0.0'], 'paths' => ['/pets' => ['get' => ['responses' => $head]]]]);
        $this->writeValidatedCoverage([[200, DecodedBody::present(1), 'application/json'], [201, DecodedBody::present(['id' => 3]), 'application/json']]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(requireDirect: true));
        $this->assertStringContainsString('2XX application/json        covered', $this->stdout);
        $this->assertStringContainsString('default application/json    covered, NOT DIRECT [GSO411]', $this->stdout);
    }

    #[Test]
    public function markdown_format_renders_a_step_summary_table(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([
            $this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'validated']]),
            $this->endpoint('DELETE', '/pets/{id}', [['204', '*', 'uncovered']]),
        ]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(format: 'markdown'));
        $this->assertStringContainsString('### Gesso spec patch coverage', $this->stdout);
        $this->assertStringContainsString('**1 changed response is not covered by any test.**', $this->stdout);
        $this->assertStringContainsString('| Operation | Change | Response | Coverage |', $this->stdout);
        $this->assertStringContainsString('| `DELETE /pets/{id}` | added | `204 (no content)` | UNCOVERED ([GSO401](https://studio-design.github.io/gesso/3.x/failure-codes#gso401)) |', $this->stdout);
        $this->assertStringContainsString('| `GET /legacy` | removed | — | — |', $this->stdout);
    }

    #[Test]
    public function an_added_webhook_fails_the_gate_until_a_response_is_validated(): void
    {
        $head = $this->callbackSpec();
        $head['webhooks']['ping'] = ['post' => ['responses' => ['204' => ['description' => 'Received']]]];
        $this->writeSpec('base.json', $this->callbackSpec());
        $this->writeSpec('openapi.json', $head);

        $this->writeGeneratedCoverage(static fn(OpenApiCoverageTracker $tracker) => null);
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('[Gesso] 1 operation changed against the base spec:', $this->stdout);
        $this->assertStringContainsString('  POST #/webhooks/ping', $this->stdout);
        $this->assertStringContainsString('204 (no content)    UNCOVERED [GSO401]', $this->stdout);

        $this->writeGeneratedCoverage(static fn(OpenApiCoverageTracker $tracker) => $tracker->recordResponseOn('openapi', 'POST', '#/webhooks/ping', '204', null, schemaValidated: true));
        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
    }

    #[Test]
    public function a_sending_side_request_alone_does_not_cover_a_changed_webhook(): void
    {
        $head = $this->callbackSpec();
        $head['webhooks']['ping'] = ['post' => ['responses' => ['204' => ['description' => 'Received']]]];
        $this->writeSpec('base.json', $this->callbackSpec());
        $this->writeSpec('openapi.json', $head);
        $this->writeGeneratedCoverage(static fn(OpenApiCoverageTracker $tracker) => $tracker->recordRequestOn('openapi', 'POST', '#/webhooks/ping'));

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('204 (no content)    UNCOVERED [GSO401]', $this->stdout);
    }

    #[Test]
    public function a_callback_change_flags_the_callback_and_its_parent_operation(): void
    {
        $head = $this->callbackSpec();
        $head['paths']['/subscribe']['post']['callbacks']['onData']['{$request.query.url}']['post']['requestBody'] = [
            'content' => ['application/json' => ['schema' => ['type' => 'object']]],
        ];
        $this->writeSpec('base.json', $this->callbackSpec());
        $this->writeSpec('openapi.json', $head);
        $this->writeGeneratedCoverage(static fn(OpenApiCoverageTracker $tracker) => $tracker->recordResponseOn('openapi', 'POST', self::CALLBACK, '200', null, schemaValidated: true));

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate());
        $this->assertStringContainsString('[Gesso] 2 operations changed against the base spec:', $this->stdout);
        $this->assertStringContainsString('  POST ' . self::CALLBACK . "\n    200 (no content)    covered", $this->stdout);
        $this->assertStringContainsString("  POST /subscribe\n    201 (no content)    UNCOVERED [GSO401]", $this->stdout);
    }

    #[Test]
    public function a_deleted_webhook_is_reported_but_does_not_fail_the_gate(): void
    {
        $base = $this->callbackSpec();
        $base['webhooks']['ping'] = ['post' => ['responses' => ['204' => ['description' => 'Received']]]];
        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $this->callbackSpec());
        $this->writeGeneratedCoverage(static fn(OpenApiCoverageTracker $tracker) => null);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertStringContainsString('POST #/webhooks/ping    removed from the spec (not testable)', $this->stdout);
    }

    #[Test]
    public function a_malformed_webhook_is_announced_instead_of_passing_as_a_deletion(): void
    {
        $base = $this->callbackSpec();
        $base['webhooks']['ping'] = ['post' => ['responses' => ['204' => ['description' => 'Received']]]];
        $head = $this->callbackSpec();
        $head['webhooks']['ping'] = 'not a path item';
        $this->writeSpec('base.json', $base);
        $this->writeSpec('openapi.json', $head);
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate());
        $this->assertStringContainsString("[Gesso] WARNING: spec '" . $this->workDir . "/openapi.json': webhooks[\"ping\"] is not an object (got string); omitted from the gate.\n", $this->stderr);
    }

    #[Test]
    public function markdown_format_escapes_a_pipe_in_a_webhook_name(): void
    {
        $head = $this->callbackSpec();
        $head['webhooks']['a|b'] = ['post' => ['responses' => ['204' => ['description' => 'Received']]]];
        $this->writeSpec('base.json', $this->callbackSpec());
        $this->writeSpec('openapi.json', $head);
        $this->writeGeneratedCoverage(static fn(OpenApiCoverageTracker $tracker) => null);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(format: 'markdown'));
        $this->assertStringContainsString('| `POST #/webhooks/a\|b` | added | `204 (no content)` |', $this->stdout);
    }

    #[Test]
    public function a_stray_positional_token_is_a_usage_error(): void
    {
        $options = CoverageGateCommand::parseArgv(['coverage:gate', '--base-spec=base.json', '--spec=openapi.json', '--coverage=c.json']);
        $this->assertSame(['coverage:gate'], $options['invalid_options']);

        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->command()->run($options));
        $this->assertStringStartsWith('[Gesso] Unknown argument(s): coverage:gate', $this->stderr);
    }

    #[Test]
    public function a_missing_required_flag_is_a_usage_error(): void
    {
        $this->assertSame(
            CoverageGateCommand::EXIT_USAGE,
            $this->command()->run(['base_spec' => 'base.json', 'invalid_options' => []]),
        );
        $this->assertStringContainsString('--spec is required.', $this->stderr);
    }

    #[Test]
    public function an_unknown_spec_name_lists_the_available_ones(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([], specName: 'front');

        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->gate());
        $this->assertStringContainsString('has no spec named "openapi". Available: front.', $this->stderr);
        // --spec-name selects the coverage key; the gate then runs normally
        // (and here fails, because that spec recorded nothing).
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(specName: 'front'));
        $this->assertSame('', $this->stderr);
    }

    #[Test]
    public function an_unsupported_coverage_schema_version_is_a_usage_error(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        file_put_contents(
            $this->workDir . '/coverage.json',
            json_encode(['schema_version' => 2, 'specs' => []], JSON_THROW_ON_ERROR),
        );

        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->gate());
        $this->assertStringContainsString('Unsupported coverage schema_version', $this->stderr);
    }

    #[Test]
    public function an_unreadable_spec_is_a_usage_error(): void
    {
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->gate());
        $this->assertStringContainsString('Spec is not a readable file', $this->stderr);
    }

    #[Test]
    public function a_spec_shadowed_by_a_json_sibling_is_a_usage_error(): void
    {
        // The loader resolves a *name* and searches .json before .yaml, so
        // gating --spec=openapi.yaml would silently diff the JSON document.
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        file_put_contents($this->workDir . '/openapi.yaml', "openapi: 3.0.3\n");
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->gate(spec: $this->workDir . '/openapi.yaml'));
        $this->assertStringContainsString(
            'selects ' . $this->workDir . '/openapi.json before the requested ' . $this->workDir . '/openapi.yaml',
            $this->stderr,
        );
    }

    #[Test]
    public function a_base_spec_shadowed_by_a_json_sibling_is_a_usage_error(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        file_put_contents($this->workDir . '/base.yaml', "openapi: 3.0.3\n");
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->gate(baseSpec: $this->workDir . '/base.yaml'));
        $this->assertStringContainsString(
            'selects ' . $this->workDir . '/base.json before the requested ' . $this->workDir . '/base.yaml',
            $this->stderr,
        );
    }

    #[Test]
    public function json_format_reports_the_touched_operations(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([
            $this->endpoint('PUT', '/pets/{id}', [['200', 'application/json', 'validated']]),
            $this->endpoint('DELETE', '/pets/{id}', [['204', '*', 'uncovered']]),
        ]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(format: 'json'));

        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertSame(['schema_version', 'tool', 'summary', 'require_direct_validation', 'require_spec_digest', 'operations'], array_keys($report));
        $this->assertSame(['operations' => 3, 'uncovered' => 1, 'not_directly_validated' => 0], $report['summary']);
        $this->assertFalse($report['require_direct_validation']);
        $this->assertFalse($report['require_spec_digest']);
        $this->assertSame(CoverageGateCommand::JSON_SCHEMA_VERSION, $report['schema_version']);
        $this->assertSame(1, $report['summary']['uncovered']);
        $this->assertSame(['endpoint', 'change', 'responses'], array_keys($report['operations'][0]));
        $this->assertSame(
            ['status', 'content_type', 'change', 'scope', 'state', 'covered', 'code', 'docs_url', 'directly_validated'],
            array_keys($report['operations'][0]['responses'][0]),
        );
        $this->assertSame('GSO401', $report['operations'][0]['responses'][0]['code']);
    }

    #[Test]
    public function json_format_with_no_change_is_an_empty_operations_list(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->baseSpec());
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->gate(format: 'json'));

        $report = self::assertMatchesPublishedSchema('coverage-gate', $this->stdout);
        $this->assertSame(0, $report['summary']['operations']);
        $this->assertSame([], $report['operations']);
    }

    #[Test]
    public function unsupported_format_is_a_usage_error(): void
    {
        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->gate(format: 'yaml'));
        $this->assertStringContainsString('[Gesso] Unsupported --format=yaml.', $this->stderr);
    }

    #[Test]
    public function output_file_receives_the_same_bytes_as_stdout(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->headSpec());
        $this->writeCoverage([]);

        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(format: 'markdown'));
        $expected = $this->stdout;

        $file = $this->workDir . '/gate.md';
        $this->assertSame(CoverageGateCommand::EXIT_UNCOVERED_CHANGE, $this->gate(format: 'markdown', outputFile: $file));
        $this->assertSame('', $this->stdout);
        $this->assertSame($expected, file_get_contents($file));
    }

    #[Test]
    public function unwritable_output_file_is_a_usage_error(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->baseSpec());
        $this->writeCoverage([]);

        $this->assertSame(
            CoverageGateCommand::EXIT_USAGE,
            $this->gate(outputFile: $this->workDir . '/missing-dir/gate.txt'),
        );
        $this->assertStringContainsString('[Gesso] [GSO010] Cannot write --output-file: ', $this->stderr);
    }

    #[Test]
    public function the_coverage_path_defaults_from_gesso_php(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->baseSpec());
        $this->writeCoverage([]);
        // Relative to the gesso.php directory, not the cwd.
        file_put_contents($this->workDir . '/gesso.php', "<?php return ['coverage' => ['report_output' => ['json' => 'coverage.json']]];\n");

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->command()->run([
            'base_spec' => $this->workDir . '/base.json',
            'spec' => $this->workDir . '/openapi.json',
            'config' => $this->workDir . '/gesso.php',
        ]), $this->stderr);
        $this->assertStringContainsString('No operation changed', $this->stdout);
    }

    #[Test]
    public function an_explicit_coverage_path_wins_over_gesso_php(): void
    {
        $this->writeSpec('base.json', $this->baseSpec());
        $this->writeSpec('openapi.json', $this->baseSpec());
        $this->writeCoverage([]);
        file_put_contents($this->workDir . '/gesso.php', "<?php return ['coverage' => ['report_output' => ['json' => 'missing.json']]];\n");

        $this->assertSame(CoverageGateCommand::EXIT_OK, $this->command()->run([
            'base_spec' => $this->workDir . '/base.json',
            'spec' => $this->workDir . '/openapi.json',
            'coverage' => $this->workDir . '/coverage.json',
            'config' => $this->workDir . '/gesso.php',
        ]), $this->stderr);
    }

    #[Test]
    public function an_invalid_gesso_php_is_a_usage_error(): void
    {
        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->command()->run(['config' => $this->workDir . '/gesso.php']));
        $this->assertStringContainsString('Gesso configuration file not found', $this->stderr);

        $this->stderr = '';
        file_put_contents($this->workDir . '/gesso.php', "<?php return ['coverage' => ['report_outputs' => []]];\n");
        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->command()->run(['config' => $this->workDir . '/gesso.php']));
        $this->assertStringContainsString('coverage.report_outputs', $this->stderr);

        $this->stderr = '';
        $this->assertSame(CoverageGateCommand::EXIT_USAGE, $this->command()->run(['config' => '']));
        $this->assertStringContainsString('--config must name a gesso.php file', $this->stderr);
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     *
     * @return array<string, mixed>
     */
    private static function recursiveSpec(array $schemas, string $response): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Trees', 'version' => '1.0.0'],
            'paths' => ['/tree' => ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $response]]],
            ]]]]],
            'components' => ['schemas' => $schemas],
        ];
    }

    private function gate(
        string $format = 'text',
        ?string $specName = null,
        ?string $spec = null,
        ?string $baseSpec = null,
        ?string $outputFile = null,
        bool $requireDirect = false,
    ): int {
        $this->stdout = '';
        $this->stderr = '';

        $options = [
            'base_spec' => $baseSpec ?? $this->workDir . '/base.json',
            'spec' => $spec ?? $this->workDir . '/openapi.json',
            'coverage' => $this->workDir . '/coverage.json',
            'format' => $format,
            'invalid_options' => [],
        ];
        if ($specName !== null) {
            $options['spec_name'] = $specName;
        }
        if ($outputFile !== null) {
            $options['output_file'] = $outputFile;
        }
        if ($requireDirect) {
            $options['require_direct_validation'] = true;
        }

        return $this->command()->run($options);
    }

    private function command(): CoverageGateCommand
    {
        return new CoverageGateCommand(
            function (string $message): void {
                $this->stdout .= $message;
            },
            function (string $message): void {
                $this->stderr .= $message;
            },
        );
    }

    /** @param array<string, mixed> $spec */
    private function writeSpec(string $file, array $spec): void
    {
        file_put_contents($this->workDir . '/' . $file, json_encode($spec, JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $endpoints */
    private function writeCoverage(array $endpoints, string $specName = 'openapi'): void
    {
        file_put_contents($this->workDir . '/coverage.json', json_encode([
            'schema_version' => 3,
            'specs' => [$specName => ['endpoints' => $endpoints]],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $responses
     *
     * @return array<string, mixed>
     */
    private function endpoint(string $method, string $path, array $responses): array
    {
        return [
            'endpoint' => $method . ' ' . $path,
            'method' => $method,
            'path' => $path,
            'responses' => array_map(static fn(array $row): array => [
                'status_key' => $row[0],
                'content_type_key' => $row[1],
                'response_state' => $row[2],
            ], $responses),
        ];
    }

    /**
     * Write the JSON report the PHPUnit extension would produce for the head
     * spec after `$record` ran against a fresh tracker.
     *
     * @param callable(OpenApiCoverageTracker): mixed $record
     */
    private function writeGeneratedCoverage(callable $record): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $tracker = new OpenApiCoverageTracker();
        $record($tracker);
        file_put_contents($this->workDir . '/coverage.json', JsonCoverageRenderer::render(['openapi' => $tracker->computeCoverageOn('openapi')]));
        OpenApiSpecLoader::reset();
    }

    /**
     * Write the JSON report a test run would produce after `$observations`
     * went through the real response validator against `openapi.json`.
     *
     * @param list<array{int, DecodedBody, ?string}> $observations status, body, Content-Type
     * @param list<string> $skip
     */
    private function writeValidatedCoverage(array $observations, array $skip = []): void
    {
        $this->writeGeneratedCoverage(static function (OpenApiCoverageTracker $tracker) use ($observations, $skip): void {
            OpenApiCoverageTracker::resetCurrent();
            OpenApiCoverageTracker::setCurrent($tracker);
            $validator = new OpenApiResponseValidator(strictRequiredTracker: new StrictRequiredTracker(), skipResponseCodes: $skip);
            foreach ($observations as [$status, $body, $contentType]) {
                $validator->validate('openapi', 'GET', '/pets', $status, $body, $contentType);
            }
            OpenApiCoverageTracker::resetCurrent();
        });
    }

    /**
     * Issue #1013's `GET /pets`, with `$changedKey`'s schema different on the base.
     */
    private function writeFallbackSpecs(string $changedKey): void
    {
        $base = $this->fallbackResponses();
        $base[$changedKey]['content']['application/json']['schema'] = ['type' => 'boolean'];
        $this->writeOperationSpecs($base, $this->fallbackResponses());
    }

    /** @return array<array-key, array<string, mixed>> */
    private function fallbackResponses(): array
    {
        $json = static fn(string $type): array => ['description' => $type, 'content' => ['application/json' => ['schema' => ['type' => $type]]]];

        return ['200' => $json('integer'), '2XX' => $json('object'), 'default' => $json('string')];
    }

    /**
     * @param array<array-key, mixed> $baseResponses
     * @param array<array-key, mixed> $headResponses
     */
    private function writeOperationSpecs(array $baseResponses, array $headResponses): void
    {
        $spec = static fn(array $responses): array => [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Pets', 'version' => '1.0.0'],
            'paths' => ['/pets' => ['get' => ['responses' => $responses]]],
        ];
        $this->writeSpec('base.json', $spec($baseResponses));
        $this->writeSpec('openapi.json', $spec($headResponses));
    }

    /** @return array<string, mixed> */
    private function callbackSpec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Hooks', 'version' => '1.0.0'],
            'paths' => [
                '/subscribe' => [
                    'post' => [
                        'responses' => ['201' => ['description' => 'Subscribed']],
                        'callbacks' => [
                            'onData' => [
                                '{$request.query.url}' => [
                                    'post' => ['responses' => ['200' => ['description' => 'Received']]],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function baseSpec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Pets', 'version' => '1.0.0'],
            'paths' => [
                '/pets/{id}' => [
                    'put' => [
                        'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                        'responses' => [
                            '200' => [
                                'description' => 'ok',
                                'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]]],
                            ],
                        ],
                    ],
                ],
                '/legacy' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function headSpec(): array
    {
        $spec = $this->baseSpec();
        unset($spec['paths']['/legacy']);
        $spec['paths']['/pets/{id}']['put']['responses']['200']['content']['application/json']['schema']['properties']['name']
            = ['type' => 'string'];
        $spec['paths']['/pets/{id}']['delete'] = [
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
            'responses' => ['204' => ['description' => 'deleted']],
        ];

        return $spec;
    }
}
