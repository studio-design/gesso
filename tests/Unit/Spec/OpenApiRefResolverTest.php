<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Internal\OpenApiDocumentShapeNormalizer;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Tests\Helpers\StripsSchemaOrigins;

use function array_keys;
use function get_object_vars;
use function json_encode;
use function memory_get_usage;
use function serialize;
use function str_repeat;
use function unserialize;

class OpenApiRefResolverTest extends TestCase
{
    use StripsSchemaOrigins;

    #[Test]
    public function resolves_simple_internal_ref(): void
    {
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'required' => ['id']],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Pet'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve($spec));

        $schema = $resolved['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(['type' => 'object', 'required' => ['id']], $schema);
    }

    #[Test]
    public function records_implicit_schema_name_only_for_direct_composition_refs(): void
    {
        $marker = OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION;
        $resolved = OpenApiRefResolver::resolve([
            'components' => ['schemas' => [
                'Cat' => ['type' => 'object', 'required' => ['meow']],
            ]],
            'schema' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/Cat'],
                    ['type' => 'object', $marker => 'Spoofed'],
                ],
            ],
        ]);

        $this->assertSame('Cat', $resolved['schema']['oneOf'][0][$marker]);
        $this->assertArrayNotHasKey($marker, $resolved['schema']['oneOf'][1]);
    }

    #[Test]
    public function preserves_provenance_names_as_component_and_property_names(): void
    {
        $names = [
            'x-studio-openapi-contract-testing-implicit-schema-name',
            OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION,
        ];
        $schemas = [];
        $properties = [];
        foreach ($names as $name) {
            $schemas[$name] = ['type' => 'string'];
            $properties[$name] = ['$ref' => '#/components/schemas/' . $name];
        }
        $schemas['Holder'] = [
            'type' => 'object',
            'properties' => $properties,
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'components' => ['schemas' => $schemas],
        ]));

        foreach ($names as $name) {
            $this->assertSame(['type' => 'string'], $resolved['components']['schemas'][$name]);
            $this->assertSame(
                ['type' => 'string'],
                $resolved['components']['schemas']['Holder']['properties'][$name],
            );
        }
    }

    #[Test]
    public function resolves_nested_refs(): void
    {
        $spec = [
            'components' => [
                'schemas' => [
                    'A' => ['$ref' => '#/components/schemas/B'],
                    'B' => ['$ref' => '#/components/schemas/C'],
                    'C' => ['type' => 'string'],
                ],
            ],
            'paths' => [
                '/x' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/A'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve($spec));

        $schema = $resolved['paths']['/x']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(['type' => 'string'], $schema);
    }

    #[Test]
    public function resolves_ref_inside_resolved_target(): void
    {
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => [
                        'type' => 'object',
                        'properties' => [
                            'category' => ['$ref' => '#/components/schemas/Category'],
                        ],
                    ],
                    'Category' => ['type' => 'string'],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Pet'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve($spec));

        $schema = $resolved['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(
            [
                'type' => 'object',
                'properties' => [
                    'category' => ['type' => 'string'],
                ],
            ],
            $schema,
        );
    }

    #[Test]
    public function resolves_ref_with_json_pointer_escapes(): void
    {
        // Segment containing '/' is encoded as '~1'; '~' is encoded as '~0'.
        // Order when decoding matters: '~1' first, then '~0'.
        $spec = [
            'components' => [
                'schemas' => [
                    'weird/name~with~tildes' => ['type' => 'string'],
                ],
            ],
            'paths' => [
                '/x' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            '$ref' => '#/components/schemas/weird~1name~0with~0tildes',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve($spec));

        $schema = $resolved['paths']['/x']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(['type' => 'string'], $schema);
    }

    #[Test]
    public function resolves_ref_with_url_encoded_segment(): void
    {
        // OpenAPI path keys with '/' are legal; inside a JSON Pointer they get '~1',
        // but consumers sometimes URL-encode too. Accept both.
        $spec = [
            'paths' => [
                '/pets' => ['get' => ['operationId' => 'listPets']],
            ],
            'alias' => ['$ref' => '#/paths/~1pets'],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(['get' => ['operationId' => 'listPets']], $resolved['alias']);
    }

    #[Test]
    public function ref_with_siblings_drops_siblings(): void
    {
        // Per OAS 3.0, sibling keys of $ref are ignored. The resolver should
        // replace the node entirely with the target.
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'required' => ['id']],
                ],
            ],
            'holder' => [
                '$ref' => '#/components/schemas/Pet',
                'description' => 'ignored per OAS 3.0',
                'example' => 'ignored too',
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(['type' => 'object', 'required' => ['id']], $resolved['holder']);
    }

    #[Test]
    public function leaves_spec_without_refs_unchanged(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'no refs', 'version' => '1.0'],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'description' => 'ok',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['type' => 'object'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->assertSame($spec, self::withoutOrigins(OpenApiRefResolver::resolve($spec)));
    }

    #[Test]
    public function resolves_ref_targeting_array_index(): void
    {
        // RFC 6901 allows numeric segments to address list elements. `$ref`s
        // pointing to `parameters[0]` are common when aliasing operation-level
        // definitions; the walker must descend through numeric keys correctly.
        $spec = [
            'paths' => [
                '/pets' => [
                    'parameters' => [
                        [
                            'name' => 'petId',
                            'in' => 'path',
                            'required' => true,
                            'schema' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
            'alias' => ['$ref' => '#/paths/~1pets/parameters/0'],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame('petId', $resolved['alias']['name']);
        $this->assertSame('path', $resolved['alias']['in']);
    }

    #[Test]
    public function resolves_ref_to_empty_object_target(): void
    {
        // An empty-object schema is legal (matches anything). The walker's
        // foreach must handle the zero-child case cleanly.
        $spec = [
            'components' => [
                'schemas' => [
                    'AnyShape' => [],
                ],
            ],
            'alias' => ['$ref' => '#/components/schemas/AnyShape'],
        ];

        $this->assertSame([], OpenApiRefResolver::resolve($spec)['alias']);
    }

    #[Test]
    public function resolves_ref_with_utf8_segment_url_encoded(): void
    {
        // Non-ASCII schema names are valid JSON. URL-aware tooling often
        // percent-encodes them in refs; rawurldecode() must run before the
        // JSON Pointer escape unwinding so both forms resolve.
        $spec = [
            'components' => [
                'schemas' => [
                    'ペット' => ['type' => 'string'],
                ],
            ],
            'alias' => ['$ref' => '#/components/schemas/%E3%83%9A%E3%83%83%E3%83%88'],
        ];

        $this->assertSame(
            ['type' => 'string'],
            OpenApiRefResolver::resolve($spec)['alias'],
        );
    }

    #[Test]
    public function resolves_ref_inside_all_of_composition(): void
    {
        // allOf/oneOf/anyOf arrays are the most common place `$ref` appears
        // in practice. A regression in list-index walking would surface here
        // first.
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'required' => ['id']],
                    'Named' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/Pet'],
                            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                        ],
                    ],
                ],
            ],
            'alias' => ['$ref' => '#/components/schemas/Named'],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            ['type' => 'object', 'required' => ['id']],
            $resolved['alias']['allOf'][0],
        );
    }

    #[Test]
    public function throws_local_ref_requires_source_file_when_no_source_passed(): void
    {
        // Legacy single-arg `resolve()` cannot decide where `./other.json`
        // lives, so external refs are rejected up front rather than
        // silently mishandled. See OpenApiRefResolverExternalRefsTest for
        // the positive paths when a source file is supplied.
        $spec = [
            'components' => [
                'schemas' => [
                    'Ref' => ['$ref' => 'other.json#/components/schemas/Pet'],
                ],
            ],
        ];

        try {
            OpenApiRefResolver::resolve($spec);
            $this->fail('expected InvalidOpenApiSpecException');
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertSame(InvalidOpenApiSpecReason::LocalRefRequiresSourceFile, $e->reason);
            $this->assertStringContainsString('other.json', $e->getMessage());
        }
    }

    #[Test]
    public function throws_remote_ref_disallowed_when_allow_remote_refs_is_off(): void
    {
        // HTTP(S) ref resolution is opt-in. The default `allowRemoteRefs:
        // false` rejects every remote ref before any HTTP client check
        // runs, so a misconfigured wiring cannot accidentally hit the
        // network.
        $spec = [
            'components' => [
                'schemas' => [
                    'Ref' => ['$ref' => 'https://example.com/spec.json#/components/schemas/Pet'],
                ],
            ],
        ];

        try {
            OpenApiRefResolver::resolve($spec);
            $this->fail('expected InvalidOpenApiSpecException');
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertSame(InvalidOpenApiSpecReason::RemoteRefDisallowed, $e->reason);
        }
    }

    #[Test]
    public function keeps_a_direct_self_reference_as_a_reference(): void
    {
        $spec = [
            'components' => [
                'schemas' => [
                    'Node' => [
                        'type' => 'object',
                        'properties' => [
                            'self' => ['$ref' => '#/components/schemas/Node'],
                        ],
                    ],
                ],
            ],
            'paths' => [
                '/nodes' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Node'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        // One level is inlined; the reference back to it stays.
        $self = $resolved['components']['schemas']['Node']['properties']['self'];
        $this->assertSame('object', $self['type']);
        $this->assertSame('#/components/schemas/Node', $self['properties']['self']['$ref']);
    }

    #[Test]
    public function keeps_an_indirect_cycle_as_references(): void
    {
        $spec = [
            'components' => [
                'schemas' => [
                    'A' => [
                        'type' => 'object',
                        'properties' => [
                            'b' => ['$ref' => '#/components/schemas/B'],
                        ],
                    ],
                    'B' => [
                        'type' => 'object',
                        'properties' => [
                            'a' => ['$ref' => '#/components/schemas/A'],
                        ],
                    ],
                ],
            ],
            'paths' => [
                '/a' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/A'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $schemas = $resolved['components']['schemas'];
        $this->assertSame('#/components/schemas/A', $schemas['A']['properties']['b']['properties']['a']['$ref']);
        $this->assertSame('#/components/schemas/B', $schemas['B']['properties']['a']['properties']['b']['$ref']);
    }

    #[Test]
    public function keeps_a_three_node_cycle_as_references(): void
    {
        // The 2-node case is covered above. A 3-node cycle exercises the
        // chain length beyond the trivial minimum; a regression that only
        // checks the immediate parent would slip past.
        $spec = [
            'components' => [
                'schemas' => [
                    'A' => [
                        'properties' => [
                            'next' => ['$ref' => '#/components/schemas/B'],
                        ],
                    ],
                    'B' => [
                        'properties' => [
                            'next' => ['$ref' => '#/components/schemas/C'],
                        ],
                    ],
                    'C' => [
                        'properties' => [
                            'next' => ['$ref' => '#/components/schemas/A'],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $schemas = $resolved['components']['schemas'];
        $this->assertSame('#/components/schemas/C', $schemas['A']['properties']['next']['properties']['next']['$ref']);
        $this->assertSame('#/components/schemas/A', $schemas['B']['properties']['next']['properties']['next']['$ref']);
        $this->assertSame('#/components/schemas/B', $schemas['C']['properties']['next']['properties']['next']['$ref']);
    }

    #[Test]
    public function throws_on_unresolvable_ref(): void
    {
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object'],
                ],
            ],
            'paths' => [
                '/x' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/DoesNotExist'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('Unresolvable $ref');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function throws_on_unresolvable_ref_under_non_json_media_type(): void
    {
        // Pins the invariant that resolution is media-type-agnostic: a future
        // "skip non-JSON branches to save walk cost" optimization must not
        // silently mask broken $refs hiding under application/xml, text/plain,
        // multipart/*, etc. A broken spec is broken regardless of Content-Type.
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object'],
                ],
            ],
            'paths' => [
                '/x' => [
                    'post' => [
                        'requestBody' => [
                            'content' => [
                                'application/xml' => [
                                    'schema' => ['$ref' => '#/components/schemas/DoesNotExist'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('Unresolvable $ref');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function throws_on_non_string_ref(): void
    {
        $spec = [
            'paths' => [
                '/x' => [
                    'post' => [
                        'requestBody' => [
                            '$ref' => ['not', 'a', 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('Invalid $ref');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function throws_when_ref_target_is_not_an_object(): void
    {
        // Refs must point to object/array structures (schemas, responses, parameters, etc).
        // A ref landing on a scalar (e.g. info.version) is a malformed spec.
        $spec = [
            'info' => ['version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Bad' => ['$ref' => '#/info/version'],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('not an object');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function throws_when_ref_target_is_literal_null_not_unresolvable(): void
    {
        // A key that exists but holds `null` is a present-but-invalid target.
        // Distinguishing this from a genuinely missing segment avoids telling
        // the author "target not found" when the target is right there.
        $spec = [
            'x-placeholder' => null,
            'components' => [
                'schemas' => [
                    'Bad' => ['$ref' => '#/x-placeholder'],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('not an object');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function throws_on_bare_fragment_ref_with_clear_message(): void
    {
        // A bare fragment like '#foo' or just '#' is neither a JSON Pointer
        // nor an external URL. Surface it with a dedicated message so the
        // author doesn't mistake it for a bundling instruction.
        $spec = [
            'components' => [
                'schemas' => [
                    'Bad' => ['$ref' => '#foo'],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('bare fragment');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function throws_on_root_pointer_ref(): void
    {
        // `$ref: "#/"` points at the spec root. Substituting it would recurse
        // unboundedly before cycle detection kicks in; reject with a specific
        // message so the author sees the real problem.
        $spec = [
            'bad' => ['$ref' => '#/'],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('root pointer');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function resolves_the_same_ref_from_multiple_sites(): void
    {
        // A schema referenced twice from different operations should resolve
        // at both sites without any cross-talk or cycle false-positive.
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
                ],
            ],
            'paths' => [
                '/a' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Pet'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/b' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Pet'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve($spec));

        $expected = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]];
        $this->assertSame($expected, $resolved['paths']['/a']['get']['responses']['200']['content']['application/json']['schema']);
        $this->assertSame($expected, $resolved['paths']['/b']['get']['responses']['200']['content']['application/json']['schema']);
    }

    #[Test]
    public function resolves_refs_across_mixed_json_and_non_json_content(): void
    {
        // Pins first-match-wins independence: when a single content map
        // declares multiple media types, every sibling $ref must be resolved,
        // not just the first JSON-compatible one. Guards against a future
        // "resolve the JSON branch and stop" optimization leaving non-JSON
        // refs untouched — downstream code must never observe a half-inlined
        // content map.
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'required' => ['name']],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'post' => [
                        'requestBody' => [
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/Pet'],
                                ],
                                'application/xml' => [
                                    'schema' => ['$ref' => '#/components/schemas/Pet'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve($spec));

        $expectedSchema = ['type' => 'object', 'required' => ['name']];
        $content = $resolved['paths']['/pets']['post']['requestBody']['content'];
        $this->assertSame($expectedSchema, $content['application/json']['schema']);
        $this->assertSame($expectedSchema, $content['application/xml']['schema']);
    }

    #[Test]
    public function resolves_refs_under_non_json_response_content(): void
    {
        // Symmetric counterpart of the requestBody test above: non-JSON $refs
        // in response content must also resolve. Without this pin, a future
        // "walk only requestBody.content" optimization could ship undetected
        // because the sibling test above wouldn't exercise the responses tree.
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'required' => ['id']],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/xml' => [
                                        'schema' => ['$ref' => '#/components/schemas/Pet'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve($spec));

        $schema = $resolved['paths']['/pets']['get']['responses']['200']['content']['application/xml']['schema'];
        $this->assertSame(['type' => 'object', 'required' => ['id']], $schema);
    }

    #[Test]
    public function resolves_schema_with_ref_as_property_name(): void
    {
        // Specs for JSON Patch / JSON-LD / JSON Schema payloads legally describe
        // an object with a property literally named `$ref`. The walker must
        // treat keys inside a `properties` map as property names, not as
        // Reference Object markers — otherwise load throws on a valid spec.
        $spec = [
            'components' => [
                'schemas' => [
                    'JsonPatch' => [
                        'type' => 'object',
                        'properties' => [
                            '$ref' => ['type' => 'string'],
                            'value' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
            'paths' => [
                '/patches' => [
                    'get' => [
                        'responses' => [
                            '200' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/JsonPatch'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve($spec));

        $schema = $resolved['paths']['/patches']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(
            [
                'type' => 'object',
                'properties' => [
                    '$ref' => ['type' => 'string'],
                    'value' => ['type' => 'string'],
                ],
            ],
            $schema,
        );
    }

    #[Test]
    public function resolves_ref_inside_schema_with_ref_property_name(): void
    {
        // Pins that the property-name guard is one level deep only: the entry
        // `properties.$ref` is a schema, and if that schema itself is a
        // Reference Object it must still resolve at the next level.
        $spec = [
            'components' => [
                'schemas' => [
                    'Label' => ['type' => 'string'],
                    'Holder' => [
                        'type' => 'object',
                        'properties' => [
                            '$ref' => ['$ref' => '#/components/schemas/Label'],
                        ],
                    ],
                ],
            ],
            'alias' => ['$ref' => '#/components/schemas/Holder'],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            [
                'type' => 'object',
                'properties' => [
                    '$ref' => ['type' => 'string'],
                ],
            ],
            $resolved['alias'],
        );
    }

    #[Test]
    public function resolves_schema_with_ref_as_pattern_property_name(): void
    {
        // `patternProperties` has the same shape as `properties` (dict of
        // schemas keyed by arbitrary strings). The same context guard applies.
        $spec = [
            'components' => [
                'schemas' => [
                    'PatternHolder' => [
                        'type' => 'object',
                        'patternProperties' => [
                            '$ref' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
            'alias' => ['$ref' => '#/components/schemas/PatternHolder'],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            [
                'type' => 'object',
                'patternProperties' => [
                    '$ref' => ['type' => 'string'],
                ],
            ],
            $resolved['alias'],
        );
    }

    #[Test]
    public function resolves_schema_with_ref_as_defs_name(): void
    {
        $spec = [
            'schema' => [
                '$defs' => [
                    '$ref' => ['type' => 'string'],
                ],
            ],
        ];

        $this->assertSame($spec, self::withoutOrigins(OpenApiRefResolver::resolve($spec)));
    }

    #[Test]
    public function resolves_schema_with_ref_as_dependent_schema_property_name(): void
    {
        $spec = [
            'schema' => [
                'dependentSchemas' => [
                    '$ref' => ['type' => 'string'],
                ],
            ],
        ];

        $this->assertSame($spec, self::withoutOrigins(OpenApiRefResolver::resolve($spec)));
    }

    #[Test]
    public function resolves_ref_inside_defs_entry_named_like_a_named_map_keyword(): void
    {
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'components' => [
                'schemas' => [
                    'Target' => ['type' => 'string'],
                ],
            ],
            'schema' => [
                '$defs' => [
                    '$defs' => [
                        '$ref' => '#/components/schemas/Target',
                    ],
                ],
            ],
        ]));

        $this->assertSame(
            ['type' => 'string'],
            $resolved['schema']['$defs']['$defs'],
        );
    }

    #[Test]
    public function resolves_ref_as_additional_properties_schema(): void
    {
        // `additionalProperties` holds a single schema, not a dict of schemas,
        // so a $ref directly under it is a legitimate Reference Object and
        // must still resolve. Pins that `additionalProperties` is deliberately
        // excluded from the property-name guard.
        $spec = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'required' => ['id']],
                ],
            ],
            'alias' => [
                'type' => 'object',
                'additionalProperties' => ['$ref' => '#/components/schemas/Pet'],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            ['type' => 'object', 'required' => ['id']],
            $resolved['alias']['additionalProperties'],
        );
    }

    #[Test]
    public function resolves_nested_ref_as_property_name_inside_all_of(): void
    {
        // Pins that the property-name guard applies exactly at the children
        // of properties/patternProperties, not at every descendant. A sibling
        // $ref at a deeper schema level (inside allOf, here) must still
        // resolve as a Reference Object.
        $spec = [
            'components' => [
                'schemas' => [
                    'Label' => ['type' => 'string'],
                    'Holder' => [
                        'allOf' => [
                            [
                                'type' => 'object',
                                'properties' => [
                                    '$ref' => ['type' => 'string'],
                                    'label' => ['$ref' => '#/components/schemas/Label'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'alias' => ['$ref' => '#/components/schemas/Holder'],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            [
                'allOf' => [
                    [
                        'type' => 'object',
                        'properties' => [
                            '$ref' => ['type' => 'string'],
                            'label' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
            $resolved['alias'],
        );
    }

    #[Test]
    public function throws_on_malformed_ref_as_value_of_ref_property(): void
    {
        // The property-name guard resets exactly one level deep. When a
        // `properties.$ref` entry's VALUE is itself a malformed Reference
        // Object (non-string $ref), the resolver must still throw — otherwise
        // the one-level reset would widen into a broader silent-pass hole.
        $spec = [
            'holder' => [
                'properties' => [
                    '$ref' => [
                        '$ref' => ['not', 'a', 'string'],
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('Invalid $ref');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function preserves_ref_key_inside_schema_default_value(): void
    {
        // Schema Object's `default` is opaque user data per JSON Schema —
        // a `$ref` key inside it is a literal data field, not a Reference Object.
        $spec = [
            'components' => [
                'schemas' => [
                    'Config' => [
                        'type' => 'object',
                        'default' => ['$ref' => '#/components/schemas/Other'],
                    ],
                    'Other' => ['type' => 'string'],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            ['$ref' => '#/components/schemas/Other'],
            $resolved['components']['schemas']['Config']['default'],
        );
    }

    #[Test]
    public function preserves_ref_key_inside_schema_example_value(): void
    {
        // Schema Object's singular `example` is opaque user data per OAS 3.0.
        $spec = [
            'components' => [
                'schemas' => [
                    'Doc' => [
                        'type' => 'object',
                        'example' => ['$ref' => '#/components/schemas/Other'],
                    ],
                    'Other' => ['type' => 'string'],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            ['$ref' => '#/components/schemas/Other'],
            $resolved['components']['schemas']['Doc']['example'],
        );
    }

    #[Test]
    public function preserves_ref_key_inside_enum_member_object(): void
    {
        // JSON Schema permits object-shaped enum members; each is opaque.
        $spec = [
            'components' => [
                'schemas' => [
                    'Choices' => [
                        'enum' => [
                            ['$ref' => '#/components/schemas/Other'],
                            ['kind' => 'b'],
                        ],
                    ],
                    'Other' => ['type' => 'string'],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            [
                ['$ref' => '#/components/schemas/Other'],
                ['kind' => 'b'],
            ],
            $resolved['components']['schemas']['Choices']['enum'],
        );
    }

    #[Test]
    public function preserves_ref_key_inside_const_value(): void
    {
        // OAS 3.1 `const` is opaque. Object-shaped const is rare but valid.
        $spec = [
            'components' => [
                'schemas' => [
                    'Fixed' => [
                        'const' => ['$ref' => '#/components/schemas/Other'],
                    ],
                    'Other' => ['type' => 'string'],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            ['$ref' => '#/components/schemas/Other'],
            $resolved['components']['schemas']['Fixed']['const'],
        );
    }

    #[Test]
    public function preserves_ref_keys_inside_schema_3_1_examples_list(): void
    {
        // OAS 3.1 Schema Object `examples` is a list of opaque values
        // (distinct from the Parameter/MediaType `examples` MAP).
        $spec = [
            'components' => [
                'schemas' => [
                    'Doc' => [
                        'type' => 'object',
                        'examples' => [
                            ['$ref' => '#/components/schemas/Other'],
                            ['plain' => 'data'],
                        ],
                    ],
                    'Other' => ['type' => 'string'],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            [
                ['$ref' => '#/components/schemas/Other'],
                ['plain' => 'data'],
            ],
            $resolved['components']['schemas']['Doc']['examples'],
        );
    }

    #[Test]
    public function resolves_examples_map_entry_that_is_a_reference_object(): void
    {
        // REGRESSION GUARD (issue #219): when `examples` is a MAP (Parameter /
        // MediaType / RequestBody shape), each entry MAY itself be a
        // Reference Object — those must still resolve. This is what
        // distinguishes the map form from the Schema 3.1 list form
        // (all-opaque).
        $spec = [
            'components' => [
                'examples' => [
                    'BarExample' => [
                        'summary' => 'Shared library entry',
                        'value' => ['greeting' => 'hello'],
                    ],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'tag',
                                'in' => 'query',
                                'schema' => ['type' => 'string'],
                                'examples' => [
                                    'Foo' => ['$ref' => '#/components/examples/BarExample'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            [
                'summary' => 'Shared library entry',
                'value' => ['greeting' => 'hello'],
            ],
            $resolved['paths']['/pets']['get']['parameters'][0]['examples']['Foo'],
        );
    }

    #[Test]
    public function preserves_ref_key_inside_example_object_value_field(): void
    {
        // Example Object's `value` field is opaque per OAS 3.x. The Example
        // Object itself may resolve as a Reference Object (pinned by
        // `resolves_examples_map_entry_that_is_a_reference_object`), but its
        // `value` content is literal data.
        $spec = [
            'components' => [
                'examples' => [
                    'PatchExample' => [
                        'summary' => 'A JSON Patch example',
                        'value' => ['$ref' => '#/components/schemas/Other'],
                    ],
                ],
                'schemas' => [
                    'Other' => ['type' => 'string'],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            ['$ref' => '#/components/schemas/Other'],
            $resolved['components']['examples']['PatchExample']['value'],
        );
    }

    #[Test]
    public function preserves_ref_key_inside_server_variable_default(): void
    {
        // Server Variable's `default` is documented to be a string, but the
        // walker is structural — confirm the universal-opaque-key carve-out
        // really IS universal across all OAS object types, not just Schema.
        $spec = [
            'servers' => [
                [
                    'url' => 'https://{tenant}.api.example.com',
                    'variables' => [
                        'tenant' => [
                            'default' => ['$ref' => '#/components/schemas/Other'],
                            'description' => 'Tenant slug',
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Other' => ['type' => 'string'],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            ['$ref' => '#/components/schemas/Other'],
            $resolved['servers'][0]['variables']['tenant']['default'],
        );
    }

    #[Test]
    public function throws_on_non_string_ref_inside_examples_map_entry(): void
    {
        // Pins that the `walkExamplesMap()` ref-validation produces the same
        // NonStringRef diagnostic as the main walk() — drift between the two
        // sites would let a malformed examples-map entry surface a less
        // informative error than the rest of the spec.
        $spec = [
            'paths' => [
                '/pets' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'tag',
                                'in' => 'query',
                                'schema' => ['type' => 'string'],
                                'examples' => [
                                    'Bad' => ['$ref' => ['not', 'a', 'string']],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('Invalid $ref: expected string, got array');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function detects_circular_ref_through_examples_map_entry(): void
    {
        // Cycles that go through the map-entry Reference Object path must
        // still be detected — the new walkExamplesMap() helper threads the
        // resolver's `$chain` into the recursive walk and resolveRef calls.
        $spec = [
            'components' => [
                'examples' => [
                    'A' => ['$ref' => '#/components/examples/B'],
                    'B' => ['$ref' => '#/components/examples/A'],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'tag',
                                'in' => 'query',
                                'schema' => ['type' => 'string'],
                                'examples' => [
                                    'Entry' => ['$ref' => '#/components/examples/A'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('Circular $ref');

        OpenApiRefResolver::resolve($spec);
    }

    #[Test]
    public function examples_map_entry_ref_drops_sibling_fields(): void
    {
        // Existing `ref_with_siblings_drops_siblings` covers the general case
        // via the main walk(); this pins the same OAS 3.0 rule on the new
        // examples-map code path so the two stay in agreement.
        $spec = [
            'components' => [
                'examples' => [
                    'Bar' => ['summary' => 'shared', 'value' => 'real'],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'tag',
                                'in' => 'query',
                                'schema' => ['type' => 'string'],
                                'examples' => [
                                    'Foo' => [
                                        '$ref' => '#/components/examples/Bar',
                                        'summary' => 'sibling — dropped',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            ['summary' => 'shared', 'value' => 'real'],
            $resolved['paths']['/pets']['get']['parameters'][0]['examples']['Foo'],
        );
    }

    /** Webhook names are names, not the opaque keywords they may be spelled like (#828). */
    #[Test]
    public function resolves_ref_under_webhooks_named_like_opaque_keywords(): void
    {
        $pathItem = ['$ref' => '#/components/pathItems/Pet'];
        $spec = [
            'openapi' => '3.1.0',
            'webhooks' => ['newPet' => $pathItem, 'default' => $pathItem, 'example' => $pathItem, 'enum' => $pathItem, 'const' => $pathItem],
            'components' => ['pathItems' => ['Pet' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]]]],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        foreach (['newPet', 'default', 'example', 'enum', 'const'] as $name) {
            $this->assertSame(['post'], array_keys($resolved['webhooks'][$name]), $name);
        }
    }

    #[Test]
    public function resolves_ref_inside_property_literally_named_default(): void
    {
        // The opaque-key carve-out is structural (skip the value of a
        // `default` field) — it MUST NOT widen to "skip anywhere a key
        // named `default` appears." A schema with a property *named*
        // `default` whose value is a Reference Object must still resolve.
        $spec = [
            'components' => [
                'schemas' => [
                    'Label' => ['type' => 'string'],
                    'Settings' => [
                        'type' => 'object',
                        'properties' => [
                            'default' => ['$ref' => '#/components/schemas/Label'],
                        ],
                    ],
                ],
            ],
            'alias' => ['$ref' => '#/components/schemas/Settings'],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $this->assertSame(
            [
                'type' => 'object',
                'properties' => [
                    'default' => ['type' => 'string'],
                ],
            ],
            $resolved['alias'],
        );
    }

    #[Test]
    public function resolves_ref_inside_example_object_non_value_field(): void
    {
        // Pins the scope of the Example Object carve-out: `value` and `x-`
        // extensions are opaque, other array-shaped fields are not.
        $spec = [
            'components' => [
                'schemas' => [
                    'Label' => ['type' => 'string'],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'parameters' => [
                            [
                                'name' => 'tag',
                                'in' => 'query',
                                'schema' => ['type' => 'string'],
                                'examples' => [
                                    'Foo' => [
                                        'summary' => 'with another field',
                                        'value' => ['plain' => 'data'],
                                        'other' => ['$ref' => '#/components/schemas/Label'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resolved = OpenApiRefResolver::resolve($spec);

        $entry = $resolved['paths']['/pets']['get']['parameters'][0]['examples']['Foo'];
        $this->assertSame(['type' => 'string'], $entry['other']);
        // Sanity: value still opaque.
        $this->assertSame(['plain' => 'data'], $entry['value']);
    }

    #[Test]
    public function applies_schema_ref_siblings_for_openapi_31(): void
    {
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'components' => ['schemas' => [
                'Name' => ['type' => 'string'],
                'Nickname' => ['$ref' => '#/components/schemas/Name', 'maxLength' => 8],
            ]],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['content' => [
                'application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['name' => ['$ref' => '#/components/schemas/Name', 'minLength' => 4]],
                ]],
            ]]]]]],
        ]));

        $schema = $resolved['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(
            ['type' => 'string', 'minLength' => 4],
            $schema['properties']['name'],
        );
        $this->assertSame(
            ['type' => 'string', 'maxLength' => 8],
            $resolved['components']['schemas']['Nickname'],
            'components.schemas entries are Schema Object positions too',
        );
    }

    #[Test]
    public function ignores_schema_ref_siblings_for_openapi_30(): void
    {
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.0.3',
            'components' => ['schemas' => ['Name' => ['type' => 'string']]],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['content' => [
                'application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['name' => ['$ref' => '#/components/schemas/Name', 'minLength' => 4]],
                ]],
            ]]]]]],
        ]));

        $schema = $resolved['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(['type' => 'string'], $schema['properties']['name']);
    }

    #[Test]
    public function keeps_reference_object_substitution_when_a_non_schema_node_has_siblings(): void
    {
        $resolved = OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'components' => ['parameters' => [
                'Id' => ['name' => 'id', 'in' => 'query', 'schema' => ['type' => 'integer']],
            ]],
            'paths' => ['/pets' => ['get' => ['parameters' => [
                // Not legal per OAS 3.1 (a Reference Object only permits
                // summary/description siblings), but common in the wild.
                // Substitution — not an allOf wrapper — keeps it working.
                ['$ref' => '#/components/parameters/Id', 'required' => true],
            ]]]],
        ]);

        $this->assertSame(
            ['name' => 'id', 'in' => 'query', 'schema' => ['type' => 'integer']],
            $resolved['paths']['/pets']['get']['parameters'][0],
        );
    }

    #[Test]
    public function keeps_implicit_schema_name_when_ref_siblings_are_applied(): void
    {
        $marker = OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION;
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'components' => ['schemas' => ['Cat' => ['type' => 'object']]],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['content' => [
                'application/json' => ['schema' => ['oneOf' => [
                    ['$ref' => '#/components/schemas/Cat', 'required' => ['meow']],
                    ['$ref' => '#/components/schemas/Cat', 'description' => 'plain reference'],
                ]]],
            ]]]]]],
        ]));

        $alternatives = $resolved['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema']['oneOf'];

        $this->assertSame(
            ['type' => 'object', 'required' => ['meow'], $marker => 'Cat'],
            $alternatives[0],
            'siblings narrow how the branch validates, not which component it names',
        );
        $this->assertSame('Cat', $alternatives[1][$marker]);
    }

    #[Test]
    public function folds_the_target_into_an_existing_allof_sibling(): void
    {
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'components' => ['schemas' => [
                'Name' => ['type' => 'string'],
                'Short' => ['maxLength' => 8],
            ]],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['content' => [
                'application/json' => ['schema' => [
                    '$ref' => '#/components/schemas/Name',
                    'allOf' => [['$ref' => '#/components/schemas/Short']],
                    'minLength' => 4,
                ]],
            ]]]]]],
        ]));

        $this->assertSame(
            [
                'type' => 'string',
                'allOf' => [['maxLength' => 8]],
                'minLength' => 4,
            ],
            $resolved['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema'],
        );
    }

    #[Test]
    public function honours_the_declared_json_schema_dialect_over_the_document_version(): void
    {
        // Draft 07 requires every other member of a `$ref` object to be
        // ignored, and OAS 3.1 lets a document select it document-wide.
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'jsonSchemaDialect' => 'http://json-schema.org/draft-07/schema#',
            'components' => ['schemas' => ['Name' => ['type' => 'string']]],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['content' => [
                'application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['name' => ['$ref' => '#/components/schemas/Name', 'minLength' => 4]],
                ]],
            ]]]]]],
        ]));

        $schema = $resolved['paths']['/pets']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(['type' => 'string'], $schema['properties']['name']);
    }

    #[Test]
    public function honours_a_schema_resources_own_dollar_schema_dialect(): void
    {
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'components' => ['schemas' => [
                'Name' => ['type' => 'string'],
                'Draft07' => [
                    '$schema' => 'http://json-schema.org/draft-07/schema#',
                    'type' => 'object',
                    'properties' => ['name' => ['$ref' => '#/components/schemas/Name', 'minLength' => 4]],
                ],
                'Default' => [
                    'type' => 'object',
                    'properties' => ['name' => ['$ref' => '#/components/schemas/Name', 'minLength' => 4]],
                ],
            ]],
        ]));

        $this->assertSame(
            ['type' => 'string', '$schema' => 'https://spec.openapis.org/oas/3.1/dialect/base'],
            $resolved['components']['schemas']['Draft07']['properties']['name'],
            'the resource dialect governs its own subtree; the target keeps the resource it came from',
        );
        $this->assertSame(
            ['type' => 'string', 'minLength' => 4],
            $resolved['components']['schemas']['Default']['properties']['name'],
            'and only its own subtree',
        );
    }

    #[Test]
    public function unescape_pointer_segment_is_the_inverse_of_escape(): void
    {
        $raw = 'a/b~c~1d';

        $this->assertSame('a~1b~0c~01d', OpenApiRefResolver::escapePointerSegment($raw));
        $this->assertSame($raw, OpenApiRefResolver::unescapePointerSegment(OpenApiRefResolver::escapePointerSegment($raw)));
    }

    #[Test]
    public function shares_a_target_referenced_many_times_instead_of_copying_it(): void
    {
        $properties = [];
        for ($i = 0; $i < 300; $i++) {
            $properties['field' . $i] = ['type' => 'string', 'description' => str_repeat('d', 40) . $i];
        }
        $big = ['type' => 'object', 'properties' => $properties];
        $paths = [];
        for ($i = 0; $i < 200; $i++) {
            $paths['/r' . $i]['get']['responses']['200']['content']['application/json']['schema'] = [
                '$ref' => '#/components/schemas/Big',
            ];
        }
        $spec = ['openapi' => '3.1.0', 'paths' => $paths, 'components' => ['schemas' => ['Big' => $big]]];

        $before = memory_get_usage();
        $copy = unserialize(serialize($big));
        $oneCopy = memory_get_usage() - $before;
        unset($copy);

        $before = memory_get_usage();
        $resolved = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument(OpenApiRefResolver::resolve($spec));
        $retained = memory_get_usage() - $before;

        $this->assertSame($big, self::withoutOrigins($resolved['paths']['/r199']['get']['responses']['200']['content']['application/json']['schema']));
        // Copying per reference site retains about 200 copies. Sharing keeps
        // the in-place component plus one walked copy; the bound is generous.
        $this->assertLessThan(20 * $oneCopy, $retained);
    }

    #[Test]
    public function does_not_reuse_walked_targets_across_resolutions(): void
    {
        $spec = static fn(string $type): array => [
            'openapi' => '3.1.0',
            'paths' => ['/a' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => [
                'schema' => ['$ref' => '#/components/schemas/Pet'],
            ]]]]]]],
            'components' => ['schemas' => ['Pet' => ['type' => $type]]],
        ];
        $schemaOf = static fn(array $resolved): mixed => $resolved['paths']['/a']['get']['responses']['200']['content']['application/json']['schema'];

        $this->assertSame(['type' => 'string'], $schemaOf(self::withoutOrigins(OpenApiRefResolver::resolve($spec('string')))));
        $this->assertSame(['type' => 'integer'], $schemaOf(self::withoutOrigins(OpenApiRefResolver::resolve($spec('integer')))));
    }

    #[Test]
    public function leaves_objects_in_a_shared_target_unmodified_by_per_site_processing(): void
    {
        // The decoder keeps some nodes as stdClass (empty maps, a tagged
        // `links` list). Arrays are shared copy-on-write, but object handles
        // are shared by every site — already before memoization, since each
        // site copied the same frozen root. They stay correct only while no
        // per-site step writes into them; pin that.
        $blob = new stdClass();
        $links = (object) [(object) ['operationId' => 'getA']];
        $site = static fn(array $siblings): array => ['get' => ['responses' => ['200' => [
            'description' => 'ok',
            'links' => ['$ref' => '#/components/links/Shared'],
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Shared'] + $siblings]],
        ]]]];
        $spec = [
            'openapi' => '3.1.0',
            'paths' => ['/a' => $site(['minProperties' => 1]), '/b' => $site(['maxProperties' => 3])],
            'components' => [
                'schemas' => ['Shared' => ['type' => 'object', 'x-blob' => $blob]],
                'links' => ['Shared' => ['l' => $links]],
            ],
        ];

        $resolved = OpenApiDocumentShapeNormalizer::normalizeResolvedDocument(OpenApiRefResolver::resolve($spec));

        $this->assertSame(1, $resolved['paths']['/a']['get']['responses']['200']['content']['application/json']['schema']['minProperties']);
        $this->assertArrayNotHasKey('minProperties', $resolved['paths']['/b']['get']['responses']['200']['content']['application/json']['schema']);
        $this->assertSame([], get_object_vars($blob));
        $this->assertSame('{"0":{"operationId":"getA"}}', json_encode($links));
    }

    #[Test]
    public function copies_of_an_id_resource_drop_the_id_the_definition_keeps(): void
    {
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve(['openapi' => '3.1.0', 'components' => ['schemas' => [
            'Pet' => [
                '$id' => 'https://example.test/pet',
                '$defs' => ['Tag' => ['$id' => 'tag', 'type' => 'string']],
                'properties' => ['tag' => ['$ref' => 'tag']],
            ],
            'ByUri' => ['$ref' => 'https://example.test/pet'],
        ]]]));
        $schemas = $resolved['components']['schemas'];

        $this->assertSame('https://example.test/pet', $schemas['Pet']['$id']);
        $this->assertSame('tag', $schemas['Pet']['$defs']['Tag']['$id']);
        $this->assertSame(['type' => 'string'], $schemas['Pet']['properties']['tag']);
        $this->assertArrayNotHasKey('$id', $schemas['ByUri']);
        $this->assertArrayNotHasKey('$id', $schemas['ByUri']['$defs']['Tag']);
    }

    #[Test]
    public function an_extension_keeps_its_value(): void
    {
        $data = ['$ref' => '#/nope', 'schema' => ['$ref' => 5], 'content' => ['application/json' => ['schema' => false]]];
        $spec = [
            'openapi' => '3.1.0',
            'x-root' => $data,
            'paths' => [
                'x-paths' => $data,
                '/pets' => [
                    'x-path-item' => $data,
                    'get' => [
                        'x-operation' => $data,
                        'x-list' => [$data],
                        'parameters' => [['name' => 'q', 'in' => 'query', 'x-parameter' => $data, 'examples' => ['one' => ['value' => 1, 'x-example' => $data]]]],
                        'responses' => ['200' => ['description' => 'ok'], 'x-responses' => $data],
                    ],
                ],
            ],
            'components' => ['x-components' => $data, 'schemas' => ['Pet' => ['type' => 'object', 'x-schema' => $data]]],
        ];

        $this->assertSame($spec, self::withoutOrigins(OpenApiRefResolver::resolve($spec)));
    }

    #[Test]
    public function a_name_that_starts_like_an_extension_still_resolves(): void
    {
        $tag = ['$ref' => '#/components/schemas/x-tag'];
        $header = ['schema' => $tag];
        $media = ['schema' => $tag, 'encoding' => ['x-part' => ['headers' => ['x-part-header' => $header]]]];
        $response = ['description' => 'ok', 'headers' => ['x-rate-limit' => $header], 'content' => ['x-world/x-vrml' => $media]];
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.0.3',
            'paths' => ['/pets' => ['additionalOperations' => ['x-purge' => ['responses' => ['200' => $response]]], 'get' => [
                'responses' => ['200' => $response],
                'callbacks' => ['x-event' => ['{$url}' => ['post' => ['responses' => ['200' => $response]]]]],
            ]]],
            'components' => [
                'responses' => ['x-ok' => $response],
                'schemas' => [
                    'x-tag' => ['type' => 'string'],
                    'Pet' => ['properties' => ['x-tag' => $tag], 'dependencies' => ['x-tag' => $tag]],
                ],
            ],
        ]));

        $string = ['type' => 'string'];
        $responses = [
            $resolved['paths']['/pets']['get']['responses']['200'],
            $resolved['paths']['/pets']['get']['callbacks']['x-event']['{$url}']['post']['responses']['200'],
            $resolved['paths']['/pets']['additionalOperations']['x-purge']['responses']['200'],
            $resolved['components']['responses']['x-ok'],
        ];
        foreach ($responses as $actual) {
            $this->assertSame($string, $actual['headers']['x-rate-limit']['schema']);
            $this->assertSame($string, $actual['content']['x-world/x-vrml']['schema']);
            $this->assertSame($string, $actual['content']['x-world/x-vrml']['encoding']['x-part']['headers']['x-part-header']['schema']);
        }
        $this->assertSame($string, $resolved['components']['schemas']['Pet']['properties']['x-tag']);
        $this->assertSame($string, $resolved['components']['schemas']['Pet']['dependencies']['x-tag']);
    }

    #[Test]
    public function an_id_below_a_media_type_named_like_an_extension_is_a_resource(): void
    {
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'components' => [
                'responses' => ['Scene' => ['content' => ['x-world/x-vrml' => ['schema' => ['$id' => 'https://example.test/scene', 'type' => 'string']]]]],
                'schemas' => ['Scene' => ['$ref' => 'https://example.test/scene']],
            ],
        ]));

        $this->assertSame(['type' => 'string'], $resolved['components']['schemas']['Scene']);
    }

    #[Test]
    public function a_reference_into_an_extension_resolves(): void
    {
        $resolved = self::withoutOrigins(OpenApiRefResolver::resolve([
            'openapi' => '3.1.0',
            'x-shared' => ['Pet' => ['properties' => ['name' => ['$ref' => '#/x-shared/Name']]], 'Name' => ['type' => 'string']],
            'components' => ['schemas' => ['Pet' => ['$ref' => '#/x-shared/Pet']]],
        ]));

        $this->assertSame(['type' => 'string'], $resolved['components']['schemas']['Pet']['properties']['name']);
    }

    #[Test]
    public function finds_a_cycle_through_an_id_reference(): void
    {
        $resolved = OpenApiRefResolver::resolve(['openapi' => '3.1.0', 'components' => ['schemas' => [
            'Node' => ['$id' => 'https://example.test/node', 'properties' => ['next' => ['$ref' => 'node']]],
        ]]]);

        $next = $resolved['components']['schemas']['Node']['properties']['next']['properties']['next'];
        $this->assertInstanceOf(RecursiveSchema::class, $next[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION]);
    }

    #[Test]
    public function a_missing_pointer_in_an_id_resource_is_unresolvable(): void
    {
        try {
            OpenApiRefResolver::resolve(['openapi' => '3.1.0', 'components' => ['schemas' => [
                'List' => ['$id' => 'https://example.test/list', 'type' => 'array'],
                'Use' => ['$ref' => 'https://example.test/list#/$defs/Missing'],
            ]]]);
            $this->fail('expected InvalidOpenApiSpecException');
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertSame(InvalidOpenApiSpecReason::UnresolvableRef, $e->reason);
            $this->assertStringContainsString('https://example.test/list#/$defs/Missing', $e->getMessage());
        }
    }

    #[Test]
    public function an_id_inside_opaque_data_is_not_a_resource(): void
    {
        try {
            OpenApiRefResolver::resolve(['openapi' => '3.1.0', 'components' => ['schemas' => [
                'Sample' => ['type' => 'object', 'default' => ['$id' => 'https://example.test/sample']],
                'Use' => ['$ref' => 'https://example.test/sample'],
            ]]]);
            $this->fail('expected InvalidOpenApiSpecException');
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertSame(InvalidOpenApiSpecReason::RemoteRefDisallowed, $e->reason);
        }
    }

    #[Test]
    public function a_relative_ref_naming_no_embedded_resource_keeps_the_filesystem_rules(): void
    {
        try {
            OpenApiRefResolver::resolve(['openapi' => '3.1.0', 'components' => ['schemas' => [
                'Pet' => ['$id' => 'https://example.test/pet', 'properties' => ['tag' => ['$ref' => 'other.json']]],
            ]]]);
            $this->fail('expected InvalidOpenApiSpecException');
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertSame(InvalidOpenApiSpecReason::LocalRefRequiresSourceFile, $e->reason);
        }
    }
}
