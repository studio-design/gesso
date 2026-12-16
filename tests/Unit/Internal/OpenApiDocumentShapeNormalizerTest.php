<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Internal\OpenApiDocumentShapeNormalizer;
use Studio\Gesso\Spec\OpenApiRefResolver;
use WeakReference;

use function memory_get_usage;
use function str_repeat;

final class OpenApiDocumentShapeNormalizerTest extends TestCase
{
    #[Test]
    public function body_examples_are_literal_but_structural_and_schema_nodes_stay_normalized(): void
    {
        $empty = new stdClass();
        $body = ['content' => ['application/json' => [
            'example' => ['object' => $empty, 'array' => [], '$ref' => 'literal-not-a-reference'],
            'examples' => ['empty' => ['value' => $empty]],
            'schema' => ['type' => 'object', 'properties' => ['example' => $empty]],
        ]]];
        $document = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument([
            'paths' => ['/body' => ['post' => ['requestBody' => $body, 'responses' => ['200' => $body]]]],
            'components' => ['requestBodies' => ['Body' => $body], 'responses' => ['Body' => $body], 'examples' => ['empty' => ['value' => $empty]]],
        ]);
        foreach ([
            $document['paths']['/body']['post']['requestBody'],
            $document['paths']['/body']['post']['responses']['200'],
            $document['components']['requestBodies']['Body'],
            $document['components']['responses']['Body'],
        ] as $normalized) {
            $media = $normalized['content']['application/json'];
            $this->assertSame($empty, $media['example']['object']);
            $this->assertSame([], $media['example']['array']);
            $this->assertSame('literal-not-a-reference', $media['example']['$ref']);
            $this->assertSame($empty, $media['examples']['empty']['value']);
            $this->assertSame([], $media['schema']['properties']['example']);
        }
        $this->assertSame($empty, $document['components']['examples']['empty']['value']);
    }

    #[Test]
    public function declared_values_keep_their_json_types_but_properties_named_like_them_stay_normalized(): void
    {
        $empty = new stdClass();
        $declared = ['const' => $empty, 'enum' => [$empty, ['a' => $empty]], 'default' => $empty, 'example' => ['child' => $empty, 'list' => []], 'examples' => [[$empty]]];
        $document = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument([
            'paths' => ['/p' => ['get' => [
                'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => $declared, 'example' => $empty]],
                'requestBody' => ['content' => ['multipart/form-data' => ['encoding' => ['example' => $empty]]]],
            ]]],
            'servers' => [['url' => '/{default}', 'variables' => ['default' => ['default' => 'v', 'x-meta' => $empty]]]],
            'components' => ['schemas' => [
                'S' => ['type' => 'object', 'properties' => ['const' => $empty, 'enum' => ['items' => $empty]], 'items' => $declared],
                'default' => ['properties' => $empty],
            ]],
        ]);

        $parameter = $document['paths']['/p']['get']['parameters'][0];
        $this->assertSame($declared, $parameter['schema']);
        $this->assertSame($empty, $parameter['example']);
        $this->assertSame($declared, $document['components']['schemas']['S']['items']);
        $this->assertSame(['const' => [], 'enum' => ['items' => []]], $document['components']['schemas']['S']['properties']);
        $this->assertSame(['properties' => []], $document['components']['schemas']['default']);
        // Part names and server variable names are names, not keywords.
        $this->assertSame([], $document['paths']['/p']['get']['requestBody']['content']['multipart/form-data']['encoding']['example']);
        $this->assertSame([], $document['servers'][0]['variables']['default']['x-meta']);
    }

    #[Test]
    public function preserves_empty_object_security_container_for_validation(): void
    {
        $document = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument([
            'security' => new stdClass(),
            'paths' => [
                '/pets' => [
                    'get' => ['security' => new stdClass()],
                ],
            ],
        ]);

        $this->assertInstanceOf(stdClass::class, $document['security']);
        $this->assertInstanceOf(stdClass::class, $document['paths']['/pets']['get']['security']);
    }

    #[Test]
    public function preserves_empty_objects_only_in_structural_security_requirement_lists(): void
    {
        $document = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument([
            'security' => [new stdClass()],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'security' => [new stdClass()],
                        'callbacks' => [
                            'updated' => [
                                '{$request.body#/callbackUrl}' => [
                                    'post' => ['security' => [new stdClass()]],
                                ],
                            ],
                        ],
                    ],
                    'additionalOperations' => [
                        'COPY' => ['security' => [new stdClass()]],
                    ],
                ],
            ],
            'webhooks' => [
                'petUpdated' => [
                    'post' => ['security' => [new stdClass()]],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Payload' => [
                        'type' => 'object',
                        'required' => ['security'],
                        'properties' => ['security' => new stdClass()],
                    ],
                ],
                'pathItems' => [
                    'Pets' => ['get' => ['security' => [new stdClass()]]],
                ],
                'callbacks' => [
                    'Updated' => [
                        '{$request.body#/callbackUrl}' => [
                            'post' => ['security' => [new stdClass()]],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertInstanceOf(stdClass::class, $document['security'][0]);
        $this->assertInstanceOf(stdClass::class, $document['paths']['/pets']['get']['security'][0]);
        $this->assertInstanceOf(
            stdClass::class,
            $document['paths']['/pets']['get']['callbacks']['updated']['{$request.body#/callbackUrl}']['post']['security'][0],
        );
        $this->assertInstanceOf(
            stdClass::class,
            $document['paths']['/pets']['additionalOperations']['COPY']['security'][0],
        );
        $this->assertInstanceOf(stdClass::class, $document['webhooks']['petUpdated']['post']['security'][0]);
        $this->assertInstanceOf(
            stdClass::class,
            $document['components']['pathItems']['Pets']['get']['security'][0],
        );
        $this->assertInstanceOf(
            stdClass::class,
            $document['components']['callbacks']['Updated']['{$request.body#/callbackUrl}']['post']['security'][0],
        );
        $this->assertSame([], $document['components']['schemas']['Payload']['properties']['security']);
    }

    #[Test]
    public function keeps_a_normalized_map_shared_between_its_uses(): void
    {
        $properties = ['extension' => new stdClass()];
        for ($i = 0; $i < 300; $i++) {
            $properties['field' . $i] = ['type' => 'string', 'description' => str_repeat('d', 40) . $i];
        }
        $big = ['type' => 'object', 'properties' => $properties];
        $paths = [];
        for ($i = 0; $i < 200; $i++) {
            $paths['/r' . $i]['get']['responses']['200']['content']['application/json']['schema'] = ['$ref' => '#/components/schemas/Big'];
        }
        $resolved = OpenApiRefResolver::resolve(['openapi' => '3.1.0', 'paths' => $paths, 'components' => ['schemas' => ['Big' => $big]]]);

        // Only the property table is at stake: its children were always shared.
        $before = memory_get_usage();
        $table = $properties;
        $table['extension'] = [];
        $oneTable = memory_get_usage() - $before;

        $before = memory_get_usage();
        $document = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument($resolved);
        $retained = memory_get_usage() - $before;

        foreach (['/r0', '/r199'] as $path) {
            $this->assertSame($table, $document['paths'][$path]['get']['responses']['200']['content']['application/json']['schema']['properties']);
        }
        // One table per use would retain about 200 of them.
        $this->assertLessThan(50 * $oneTable, $retained);
    }

    #[Test]
    public function a_reused_map_keeps_the_shape_of_each_context(): void
    {
        $empty = new stdClass();
        $map = ['security' => $empty, 'default' => $empty, 'example' => $empty, 'const' => $empty, 'enum' => $empty, 'list' => []];
        $named = ['security' => [], 'default' => [], 'example' => [], 'const' => [], 'enum' => [], 'list' => []];
        $keywords = ['security' => [], 'default' => $empty, 'example' => $empty, 'const' => $empty, 'enum' => [], 'list' => []];
        $links = (object) ['0' => ['operationId' => 'getA']];
        $schema = [
            'properties' => $map,
            'patternProperties' => $map,
            'default' => $map,
            'example' => $map,
            'const' => $map,
            'x-data' => $map,
            'enum' => [$empty, $map],
            'items' => ['properties' => $map, 'enum' => $map],
        ];
        $media = ['schema' => $schema, 'example' => $map, 'examples' => ['one' => ['value' => $map]]];
        $operation = static fn(mixed $security, mixed $links): array => [
            'security' => $security,
            'responses' => ['200' => ['links' => $links, 'content' => ['application/json' => $media]]],
        ];
        $document = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument([
            'paths' => [
                '/a' => ['get' => $operation([$empty], $links)],
                '/b' => ['get' => $operation($empty, $empty) + ['callbacks' => ['done' => ['{$url}' => ['post' => $operation([$empty], $links)]]]]],
                '/c' => ['get' => $operation([[]], $map)],
            ],
            'components' => ['schemas' => ['S' => $schema] + $map],
        ]);

        $a = $document['paths']['/a']['get'];
        $b = $document['paths']['/b']['get'];
        $c = $document['paths']['/c']['get'];
        $callback = $b['callbacks']['done']['{$url}']['post'];
        $normalizedSchema = [
            'properties' => $named,
            'patternProperties' => $named,
            'default' => $map,
            'example' => $map,
            'const' => $map,
            'x-data' => $keywords,
            'enum' => [$empty, $map],
            'items' => ['properties' => $named, 'enum' => $keywords],
        ];
        foreach ([$a, $b, $c, $callback] as $normalized) {
            $media = $normalized['responses']['200']['content']['application/json'];
            $this->assertSame($normalizedSchema, $media['schema']);
            $this->assertSame($map, $media['example']);
            $this->assertSame($map, $media['examples']['one']['value']);
        }
        $this->assertSame(['S' => $normalizedSchema] + $named, $document['components']['schemas']);

        $this->assertSame([$empty], $a['security']);
        $this->assertSame($empty, $b['security']);
        $this->assertSame([[]], $c['security']);
        $this->assertSame([$empty], $callback['security']);
        $this->assertSame($links, $a['responses']['200']['links']);
        $this->assertSame([], $b['responses']['200']['links']);
        $this->assertSame($named, $c['responses']['200']['links']);
        $this->assertSame($links, $callback['responses']['200']['links']);
    }

    #[Test]
    public function maps_that_only_look_alike_are_normalized_separately(): void
    {
        $map = static fn(array $second, stdClass $default): array => ['properties' => [
            'id' => ['type' => 'integer'],
            'second' => $second,
            'extension' => new stdClass(),
            'last' => ['default' => $default],
        ]];
        [$one, $two, $three] = [new stdClass(), new stdClass(), new stdClass()];
        $schemas = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument(['components' => ['schemas' => [
            'One' => $map(['type' => 'string'], $one),
            'Two' => $map(['type' => 'number'], $two),
            // Equal to Two in content, with a declared value of its own.
            'Three' => $map(['type' => 'number'], $three),
        ]]])['components']['schemas'];

        foreach (['One' => ['string', $one], 'Two' => ['number', $two], 'Three' => ['number', $three]] as $name => [$type, $default]) {
            $this->assertSame(
                ['id' => ['type' => 'integer'], 'second' => ['type' => $type], 'extension' => [], 'last' => ['default' => $default]],
                $schemas[$name]['properties'],
            );
        }
    }

    #[Test]
    public function forgets_the_maps_when_the_call_ends(): void
    {
        $default = new stdClass();
        $reference = WeakReference::create($default);
        $string = ['type' => 'string'];
        $document = ['components' => ['schemas' => ['S' => ['properties' => ['a' => $string, 'b' => $string, 'c' => $string, 'd' => ['default' => $default]]]]]];
        $normalized = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument($document);
        $this->assertSame($default, $normalized['components']['schemas']['S']['properties']['d']['default']);

        unset($default, $document, $normalized);

        $this->assertNull($reference->get());
    }
}
