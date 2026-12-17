<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Tests\Helpers\FakeHttpClient;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;

use function file_put_contents;
use function mkdir;
use function realpath;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Issue #790: the resolver records where each substituted `$ref` target was
 * declared, as `[file, pointer]` under `x-studio-gesso-schema-origin`.
 */
final class OpenApiRefResolverOriginTest extends TestCase
{
    use RemovesDirectories;

    private const ORIGIN = OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION;
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/gesso-origin-' . uniqid();
        mkdir($this->workDir . '/schemas', recursive: true);
        $this->workDir = (string) realpath($this->workDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->workDir);
        parent::tearDown();
    }

    #[Test]
    public function a_schema_ref_names_its_component_and_the_file_relative_to_the_root(): void
    {
        $resolved = $this->resolveFile([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema(['$ref' => '#/components/schemas/Pet']),
            'components' => ['schemas' => ['Pet' => ['type' => 'object']]],
        ]);

        $this->assertSame(['front.json', '/components/schemas/Pet'], $this->schema($resolved)[self::ORIGIN]);
        $this->assertSame(['front.json', '/components/schemas/Pet'], $resolved['components']['schemas']['Pet'][self::ORIGIN]);
    }

    #[Test]
    public function the_file_is_null_without_a_source_file_or_outside_every_root(): void
    {
        $spec = [
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema(['$ref' => '#/components/schemas/Pet']),
            'components' => ['schemas' => ['Pet' => ['type' => 'object']]],
        ];

        $this->assertSame([null, '/components/schemas/Pet'], $this->schema(OpenApiRefResolver::resolve($spec))[self::ORIGIN]);
        $this->assertSame(
            [null, '/components/schemas/Pet'],
            $this->schema(OpenApiRefResolver::resolve($spec, $this->workDir . '/front.json', allowedLocalRefRoots: [$this->workDir . '/schemas']))[self::ORIGIN],
        );
    }

    #[Test]
    public function an_alias_keeps_the_end_of_its_chain(): void
    {
        $resolved = OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema(['$ref' => '#/components/schemas/Alias']),
            'components' => ['schemas' => [
                'Alias' => ['$ref' => '#/components/schemas/Pet'],
                'Pet' => ['type' => 'object'],
            ]],
        ]);

        $this->assertSame([null, '/components/schemas/Pet'], $this->schema($resolved)[self::ORIGIN]);
        $this->assertSame([null, '/components/schemas/Pet'], $resolved['components']['schemas']['Alias'][self::ORIGIN]);
    }

    #[Test]
    public function external_targets_name_their_own_document(): void
    {
        file_put_contents($this->workDir . '/schemas/pet.json', '{"type":"object","properties":{"tag":{"$ref":"#/$defs/Tag"}},"$defs":{"Tag":{"type":"string"}}}');
        file_put_contents($this->workDir . '/defs.json', '{"$defs":{"Owner":{"type":"integer"}}}');

        $schema = $this->schema($this->resolveFile([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema(['type' => 'object', 'properties' => [
                'pet' => ['$ref' => './schemas/pet.json'],
                'owner' => ['$ref' => './defs.json#/$defs/Owner'],
            ]]),
        ]));

        $this->assertSame(['schemas/pet.json', ''], $schema['properties']['pet'][self::ORIGIN]);
        $this->assertSame(['schemas/pet.json', '/$defs/Tag'], $schema['properties']['pet']['properties']['tag'][self::ORIGIN]);
        $this->assertSame(['defs.json', '/$defs/Owner'], $schema['properties']['owner'][self::ORIGIN]);
    }

    #[Test]
    public function the_pointer_is_normalized_to_rfc_6901(): void
    {
        $schema = $this->schema(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema(['type' => 'object', 'properties' => [
                'slash' => ['$ref' => '#/components/schemas/a~1b'],
                'brace' => ['$ref' => '#/components/schemas/%7BWeird%7D'],
                'tilde' => ['$ref' => '#/components/schemas/c%7E0d'],
            ]]),
            'components' => ['schemas' => [
                'a/b' => ['type' => 'string'],
                '{Weird}' => ['type' => 'integer'],
                'c~d' => ['type' => 'boolean'],
            ]],
        ]));

        $this->assertSame([null, '/components/schemas/a~1b'], $schema['properties']['slash'][self::ORIGIN]);
        $this->assertSame([null, '/components/schemas/{Weird}'], $schema['properties']['brace'][self::ORIGIN]);
        $this->assertSame([null, '/components/schemas/c~0d'], $schema['properties']['tilde'][self::ORIGIN]);
    }

    #[Test]
    public function an_http_target_names_its_redacted_url(): void
    {
        $url = 'https://user:secret@example.com/pet.json?token=abc';
        $resolved = OpenApiRefResolver::resolve(
            ['openapi' => '3.1.0', 'paths' => $this->responseSchema(['$ref' => $url . '#/$defs/Pet'])],
            httpClient: new FakeHttpClient([
                'https://user:secret@example.com/pet.json?token=abc' => FakeHttpClient::jsonResponse('{"$defs":{"Pet":{"type":"object"}}}'),
            ]),
            requestFactory: new HttpFactory(),
            allowRemoteRefs: true,
            allowedRemoteRefHosts: ['example.com'],
        );

        $this->assertSame(['https://example.com/pet.json?token=[redacted]', '/$defs/Pet'], $this->schema($resolved)[self::ORIGIN]);
    }

    #[Test]
    public function an_authored_marker_is_removed(): void
    {
        $resolved = OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema(['type' => 'object', self::ORIGIN => ['spoof.json', '/spoof']]),
            'components' => ['schemas' => [
                'Pet' => ['type' => 'object', self::ORIGIN => ['spoof.json', '/spoof']],
                'Empty' => [self::ORIGIN => false],
            ]],
        ]);

        $this->assertSame(['type' => 'object'], $this->schema($resolved));
        $this->assertSame([null, '/components/schemas/Pet'], $resolved['components']['schemas']['Pet'][self::ORIGIN]);
        $this->assertSame([], $resolved['components']['schemas']['Empty']);
    }

    #[Test]
    public function only_schema_positions_and_non_empty_schemas_are_marked(): void
    {
        $resolved = OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'paths' => ['/pets' => ['get' => [
                'parameters' => [['$ref' => '#/components/parameters/Limit']],
                'responses' => ['200' => [
                    'description' => 'ok',
                    'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Any']]],
                ]],
            ]]],
            'components' => [
                'schemas' => ['Any' => []],
                'parameters' => ['Limit' => ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            ],
        ]);

        $operation = $resolved['paths']['/pets']['get'];
        $this->assertSame(['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']], $operation['parameters'][0]);
        $this->assertSame([], $operation['responses']['200']['content']['application/json']['schema']);
    }

    #[Test]
    public function applied_ref_siblings_make_the_origin_unknown(): void
    {
        $schema = $this->schema(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema(['$ref' => '#/components/schemas/Name', 'maxLength' => 5]),
            'components' => ['schemas' => ['Name' => ['type' => 'string']]],
        ]));

        $this->assertSame(['type' => 'string', 'maxLength' => 5, self::ORIGIN => false], $schema);
    }

    #[Test]
    public function a_flat_merge_drops_the_origin_of_merged_members_only(): void
    {
        $schema = $this->schema(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema([
                '$ref' => '#/components/schemas/Pet',
                'properties' => ['x' => ['maxLength' => 3]],
            ]),
            'components' => ['schemas' => [
                'Pet' => ['type' => 'object', 'properties' => [
                    'x' => ['$ref' => '#/components/schemas/Code'],
                    'y' => ['$ref' => '#/components/schemas/Code'],
                ]],
                'Code' => ['type' => 'string'],
            ]],
        ]));

        $this->assertFalse($schema[self::ORIGIN]);
        $this->assertSame(['type' => 'string', 'maxLength' => 3], $schema['properties']['x']);
        $this->assertSame([null, '/components/schemas/Code'], $schema['properties']['y'][self::ORIGIN]);
    }

    #[Test]
    public function a_target_applied_as_a_branch_keeps_its_origin_and_the_siblings_do_not_take_it(): void
    {
        // The target declares another dialect, so it is applied whole as an
        // `allOf` branch of the siblings.
        $schema = $this->schema(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema(['$ref' => '#/components/schemas/Legacy', 'minLength' => 2]),
            'components' => ['schemas' => [
                'Legacy' => ['$schema' => 'http://json-schema.org/draft-07/schema#', 'type' => 'string'],
            ]],
        ]));

        $this->assertFalse($schema[self::ORIGIN]);
        $this->assertSame(2, $schema['minLength']);
        $this->assertSame([null, '/components/schemas/Legacy'], $schema['allOf'][0][self::ORIGIN]);
    }

    #[Test]
    public function a_recursive_flat_merge_drops_the_origin_of_both_sides(): void
    {
        $schema = $this->schema(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'paths' => $this->responseSchema([
                '$ref' => '#/components/schemas/Base',
                'properties' => ['x' => ['$ref' => '#/components/schemas/Code']],
            ]),
            'components' => ['schemas' => [
                'Base' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                'Code' => ['maxLength' => 3],
            ]],
        ]));

        $this->assertFalse($schema[self::ORIGIN]);
        $this->assertSame(['type' => 'string', 'maxLength' => 3], $schema['properties']['x']);
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private function resolveFile(array $spec): array
    {
        return OpenApiRefResolver::resolve($spec, $this->workDir . '/front.json', allowedLocalRefRoots: [$this->workDir]);
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function responseSchema(array $schema): array
    {
        return ['/pets' => ['get' => ['responses' => ['200' => [
            'description' => 'ok',
            'content' => ['application/json' => ['schema' => $schema]],
        ]]]]];
    }

    /**
     * @param array<string, mixed> $resolved
     *
     * @return array<string, mixed>
     */
    private function schema(array $resolved): array
    {
        return $resolved['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema'];
    }
}
