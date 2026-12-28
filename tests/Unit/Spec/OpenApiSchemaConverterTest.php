<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use const E_USER_WARNING;
use const INF;
use const PHP_INT_MAX;

use Opis\JsonSchema\Exceptions\SchemaException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Exception\MalformedDiscriminatorException;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Tests\Helpers\GroupsSchemaViolations;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

use function explode;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;

class OpenApiSchemaConverterTest extends TestCase
{
    use GroupsSchemaViolations;

    protected function setUp(): void
    {
        // Reset the converter's "warned-once" set. The set is process-global,
        // so without per-test reset the test ordering decides whether a
        // warning fires. Run filters or test-suite reordering would otherwise
        // produce non-deterministic outcomes for the warning tests below.
        parent::setUp();
        OpenApiSchemaConverter::resetWarningStateForTesting();
    }

    protected function tearDown(): void
    {
        OpenApiSchemaConverter::resetWarningStateForTesting();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideMarker_inside_combiner_childCases(): iterable
    {
        $marked = ['type' => 'string', 'writeOnly' => true];
        $plain = ['type' => 'string'];

        yield 'allOf wrapper' => [['allOf' => [$marked], 'description' => 'd'], true];
        yield 'one marked allOf branch' => [['allOf' => [$plain, $marked]], true];
        yield 'nested allOf' => [['allOf' => [['allOf' => [$marked]]]], true];
        yield 'oneOf, every branch marked' => [['oneOf' => [$marked, ['type' => 'integer', 'writeOnly' => true]]], true];
        yield 'anyOf, every branch marked through allOf' => [['anyOf' => [['allOf' => [$marked]], $marked]], true];
        yield 'oneOf, one branch unmarked' => [['oneOf' => [$marked, $plain]], false];
        yield 'anyOf, one branch unmarked' => [['anyOf' => [$marked, ['type' => 'null']]], false];
        yield 'empty oneOf' => [['oneOf' => [], 'type' => 'string'], false];
        yield 'marker under not' => [['not' => $marked], false];
    }

    #[Test]
    public function embedded_openapi_resources_also_use_the_local_validator_dialect(): void
    {
        $schema = OpenApiSchemaConverter::convert([
            'properties' => ['child' => ['$schema' => 'https://spec.openapis.org/oas/3.2/dialect/2025-09-17', 'type' => 'integer']],
        ], OpenApiVersion::V3_2);

        $this->assertSame(OpenApiSchemaDialect::DRAFT_2020_12, $schema['properties']['child']['$schema']);
    }

    // ========================================
    // OAS 3.0 tests
    // ========================================

    #[Test]
    public function only_exact_non_negative_counts_in_schema_positions_are_normalised(): void
    {
        $value = ['maxLength' => 2.0];
        $converted = OpenApiSchemaConverter::convert([
            'properties' => [
                'maxLength' => ['maxLength' => 2.0, 'minLength' => 0.0],
                'amount' => ['minimum' => 2.5, 'maximum' => 3.0],
            ],
            'const' => $value,
            'enum' => [$value],
        ], OpenApiVersion::V3_1);

        $this->assertSame(['maxLength' => 2, 'minLength' => 0], $converted['properties']['maxLength']);
        $this->assertSame(['minimum' => 2.5, 'maximum' => 3.0], $converted['properties']['amount']);
        $this->assertSame($value, $converted['const']);
        $this->assertSame([$value], $converted['enum']);
        foreach ([2.5, -1.0, '2', INF, (float) PHP_INT_MAX + 1.0, 1e100] as $invalid) {
            $this->assertSame($invalid, OpenApiSchemaConverter::convert(['maxLength' => $invalid], OpenApiVersion::V3_1)['maxLength']);
        }
    }

    #[Test]
    public function counts_follow_the_dialect_at_each_tuple_schema(): void
    {
        $draft7 = OpenApiSchemaDialect::DRAFT_07;
        $modern = OpenApiSchemaDialect::DRAFT_2020_12;
        $tuple = ['type' => 'array', 'prefixItems' => [['minLength' => 2.0]]];
        $converted = OpenApiSchemaConverter::convert([
            'properties' => [
                'old' => $tuple,
                'new' => ['$schema' => $modern] + $tuple,
            ],
        ], OpenApiVersion::V3_1, jsonSchemaDialect: $draft7);

        $this->assertArrayNotHasKey('prefixItems', $converted['properties']['old']);
        $this->assertSame(2, $converted['properties']['new']['prefixItems'][0]['minLength']);
    }

    #[Test]
    public function v30_nullable_type_converted_to_type_array(): void
    {
        $schema = [
            'type' => 'string',
            'nullable' => true,
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame(['string', 'null'], $result['type']);
        $this->assertArrayNotHasKey('nullable', $result);
    }

    #[Test]
    public function v30_nullable_one_of_adds_null_type(): void
    {
        $schema = [
            'nullable' => true,
            'oneOf' => [
                ['type' => 'string'],
                ['type' => 'integer'],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertCount(3, $result['oneOf']);
        $this->assertSame(['type' => 'null'], $result['oneOf'][2]);
        $this->assertArrayNotHasKey('nullable', $result);
    }

    #[Test]
    public function v30_nullable_all_of_wrapped_in_one_of(): void
    {
        $schema = [
            'nullable' => true,
            'allOf' => [
                ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertArrayNotHasKey('allOf', $result);
        $this->assertArrayHasKey('oneOf', $result);
        $this->assertCount(2, $result['oneOf']);
        $this->assertArrayHasKey('allOf', $result['oneOf'][0]);
        $this->assertSame(['type' => 'null'], $result['oneOf'][1]);
        $this->assertArrayNotHasKey('nullable', $result);
    }

    #[Test]
    public function v30_nested_properties_converted_recursively(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'nullable' => true,
                ],
                'address' => [
                    'type' => 'object',
                    'nullable' => true,
                    'properties' => [
                        'city' => [
                            'type' => 'string',
                            'nullable' => true,
                        ],
                    ],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame(['string', 'null'], $result['properties']['name']['type']);
        $this->assertSame(['object', 'null'], $result['properties']['address']['type']);
        $this->assertSame(['string', 'null'], $result['properties']['address']['properties']['city']['type']);
    }

    #[Test]
    public function v30_items_nullable_converted(): void
    {
        $schema = [
            'type' => 'array',
            'items' => [
                'type' => 'string',
                'nullable' => true,
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame(['string', 'null'], $result['items']['type']);
    }

    #[Test]
    public function annotation_only_subschemas_become_true_after_stripping(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'owner' => ['allOf' => [['type' => 'object'], ['nullable' => true]]],
                'count' => ['example' => 1],
                'tags' => ['type' => 'array', 'items' => ['deprecated' => true]],
            ],
        ];

        $v30 = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);
        $this->assertTrue($v30['properties']['owner']['allOf'][1]);
        $this->assertTrue($v30['properties']['count']);
        $this->assertTrue($v30['properties']['tags']['items']);

        $v31 = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        $this->assertTrue($v31['properties']['count']);
        $this->assertTrue($v31['properties']['tags']['items']);
    }

    #[Test]
    public function v30_openapi_only_keys_removed(): void
    {
        $schema = [
            'type' => 'string',
            'description' => 'a name',
            'example' => 'John',
            'deprecated' => true,
            'readOnly' => true,
            'writeOnly' => false,
            'xml' => ['name' => 'test'],
            'externalDocs' => ['url' => 'https://example.com'],
            'discriminator' => ['propertyName' => 'type'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame('string', $result['type']);
        $this->assertSame('a name', $result['description']);
        $this->assertArrayNotHasKey('example', $result);
        $this->assertArrayNotHasKey('deprecated', $result);
        $this->assertArrayNotHasKey('readOnly', $result);
        $this->assertArrayNotHasKey('writeOnly', $result);
        $this->assertArrayNotHasKey('xml', $result);
        $this->assertArrayNotHasKey('externalDocs', $result);
        $this->assertArrayNotHasKey('discriminator', $result);
    }

    #[Test]
    public function v30_nullable_false_not_converted(): void
    {
        $schema = [
            'type' => 'string',
            'nullable' => false,
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame('string', $result['type']);
        $this->assertArrayNotHasKey('nullable', $result);
    }

    #[Test]
    public function v30_boolean_exclusive_bounds_are_lowered_to_draft07_numeric_bounds(): void
    {
        $result = OpenApiSchemaConverter::convert([
            'type' => 'number',
            'minimum' => 0,
            'exclusiveMinimum' => true,
            'maximum' => 10,
            'exclusiveMaximum' => true,
        ], OpenApiVersion::V3_0);

        $this->assertArrayNotHasKey('minimum', $result);
        $this->assertArrayNotHasKey('maximum', $result);
        $this->assertSame(0, $result['exclusiveMinimum']);
        $this->assertSame(10, $result['exclusiveMaximum']);
    }

    #[Test]
    public function v30_false_exclusive_bounds_keep_inclusive_bounds(): void
    {
        $result = OpenApiSchemaConverter::convert([
            'type' => 'number',
            'minimum' => 0,
            'exclusiveMinimum' => false,
        ], OpenApiVersion::V3_0);

        $this->assertSame(0, $result['minimum']);
        $this->assertArrayNotHasKey('exclusiveMinimum', $result);
    }

    #[Test]
    public function v31_numeric_exclusive_bounds_remain_native(): void
    {
        $result = OpenApiSchemaConverter::convert([
            'type' => 'number',
            'exclusiveMinimum' => 0.5,
            'exclusiveMaximum' => 9.5,
        ], OpenApiVersion::V3_1);

        $this->assertSame(0.5, $result['exclusiveMinimum']);
        $this->assertSame(9.5, $result['exclusiveMaximum']);
    }

    #[Test]
    public function v30_default_version_when_omitted(): void
    {
        $schema = [
            'type' => 'string',
            'nullable' => true,
        ];

        $result = OpenApiSchemaConverter::convert($schema);

        $this->assertSame(['string', 'null'], $result['type']);
    }

    // ========================================
    // OAS 3.1 tests
    // ========================================

    #[Test]
    public function v31_type_array_preserved(): void
    {
        $schema = [
            'type' => ['string', 'null'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame(['string', 'null'], $result['type']);
    }

    #[Test]
    public function v31_prefix_items_and_items_are_preserved_for_native_2020_12_validation(): void
    {
        $schema = [
            'type' => 'array',
            'prefixItems' => [['type' => 'string'], ['type' => 'integer']],
            'items' => ['type' => 'boolean'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame($schema['prefixItems'], $result['prefixItems']);
        $this->assertSame($schema['items'], $result['items']);
        $this->assertArrayNotHasKey('additionalItems', $result);
    }

    #[Test]
    public function v31_nested_prefix_items_are_preserved(): void
    {
        $schema = [
            'oneOf' => [[
                'type' => 'array',
                'prefixItems' => [['type' => 'string']],
                'items' => false,
            ]],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame($schema['oneOf'][0]['prefixItems'], $result['oneOf'][0]['prefixItems']);
        $this->assertFalse($result['oneOf'][0]['items']);
    }

    #[Test]
    public function v30_literal_additional_items_recursively_lowered_for_nullable(): void
    {
        // Draft 04 (which OAS 3.0 inherits) defines `additionalItems` as a
        // real keyword. A hand-authored 3.0 spec that uses it must still
        // see its nested 3.0-only keys (nullable, etc.) lowered — the
        // converter must recurse into additionalItems regardless of
        // whether handlePrefixItems put it there.
        $schema = [
            'type' => 'array',
            'items' => [['type' => 'string']],
            'additionalItems' => [
                'type' => 'string',
                'nullable' => true,
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertArrayHasKey('additionalItems', $result);
        $this->assertArrayNotHasKey('nullable', $result['additionalItems']);
        $this->assertSame(['string', 'null'], $result['additionalItems']['type']);
    }

    #[Test]
    public function v31_draft_2020_12_keys_preserved(): void
    {
        $schema = [
            'type' => 'object',
            '$dynamicRef' => '#meta',
            '$dynamicAnchor' => 'meta',
            'contentSchema' => ['type' => 'string'],
            'examples' => [['key' => 'value']],
            'properties' => [
                'name' => ['type' => 'string'],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame('#meta', $result['$dynamicRef']);
        $this->assertSame('meta', $result['$dynamicAnchor']);
        $this->assertSame(['type' => 'string'], $result['contentSchema']);
        $this->assertArrayNotHasKey('examples', $result);
        $this->assertSame('object', $result['type']);
        $this->assertArrayHasKey('properties', $result);
    }

    #[Test]
    public function v31_common_openapi_keys_removed(): void
    {
        $schema = [
            'type' => 'string',
            'description' => 'a name',
            'example' => 'John',
            'deprecated' => true,
            'xml' => ['name' => 'test'],
            'externalDocs' => ['url' => 'https://example.com'],
            'discriminator' => ['propertyName' => 'type'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame('string', $result['type']);
        $this->assertSame('a name', $result['description']);
        $this->assertArrayNotHasKey('example', $result);
        $this->assertArrayNotHasKey('deprecated', $result);
        $this->assertArrayNotHasKey('xml', $result);
        $this->assertArrayNotHasKey('externalDocs', $result);
        $this->assertArrayNotHasKey('discriminator', $result);
    }

    #[Test]
    public function v31_nullable_keyword_not_processed(): void
    {
        // OAS 3.1 doesn't have "nullable" — type arrays are used instead.
        // If somehow present, it should NOT be converted to type array.
        $schema = [
            'type' => 'string',
            'nullable' => true,
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        // nullable is not in the 3.1 removal list, so it stays
        // but handleNullable is NOT called for 3.1
        $this->assertSame('string', $result['type']);
    }

    #[Test]
    public function v31_nested_prefix_items_preserved_recursively(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'coordinates' => [
                    'type' => 'array',
                    'prefixItems' => [
                        ['type' => 'number'],
                        ['type' => 'number'],
                    ],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame(
            [['type' => 'number'], ['type' => 'number']],
            $result['properties']['coordinates']['prefixItems'],
        );
    }

    #[Test]
    public function v31_read_only_write_only_preserved(): void
    {
        // In 3.1, readOnly/writeOnly are valid JSON Schema keywords (Draft 07 supports them)
        $schema = [
            'type' => 'string',
            'readOnly' => true,
            'writeOnly' => false,
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        // These are NOT removed in 3.1 mode (only removed in 3.0 mode)
        $this->assertTrue($result['readOnly']);
        $this->assertFalse($result['writeOnly']);
    }

    // ========================================
    // Input immutability tests
    // ========================================

    #[Test]
    public function convert_does_not_mutate_input_schema(): void
    {
        $schema = [
            'type' => 'object',
            'nullable' => true,
            'example' => 'test',
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'nullable' => true,
                    'example' => 'John',
                ],
                'tags' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'deprecated' => true,
                    ],
                ],
            ],
        ];
        $original = $schema;

        OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame($original, $schema);
    }

    // ========================================
    // SchemaContext: readOnly / writeOnly enforcement
    // ========================================

    #[Test]
    public function response_context_write_only_property_becomes_false_subschema(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'password' => ['type' => 'string', 'writeOnly' => true],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);

        $this->assertFalse($result['properties']['password']);
        $this->assertSame(['type' => 'integer'], $result['properties']['id']);
    }

    #[Test]
    public function response_context_write_only_property_removed_from_required(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'password' => ['type' => 'string', 'writeOnly' => true],
            ],
            'required' => ['id', 'name', 'password'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);

        $this->assertSame(['id', 'name'], $result['required']);
    }

    #[Test]
    public function response_context_required_key_dropped_when_it_becomes_empty(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'password' => ['type' => 'string', 'writeOnly' => true],
            ],
            'required' => ['password'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);

        $this->assertArrayNotHasKey('required', $result);
    }

    #[Test]
    public function response_context_read_only_property_is_not_forbidden(): void
    {
        // readOnly is allowed in responses — it should pass through, and in 3.0 mode
        // the keyword itself is scrubbed as an OAS-only key (existing behaviour).
        $schema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'readOnly' => true],
            ],
            'required' => ['id'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);

        $this->assertSame(['type' => 'integer'], $result['properties']['id']);
        $this->assertSame(['id'], $result['required']);
    }

    #[Test]
    public function request_context_read_only_property_becomes_false_subschema(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'readOnly' => true],
                'name' => ['type' => 'string'],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Request);

        $this->assertFalse($result['properties']['id']);
        $this->assertSame(['type' => 'string'], $result['properties']['name']);
    }

    #[Test]
    public function request_context_read_only_property_removed_from_required(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'readOnly' => true],
                'name' => ['type' => 'string'],
            ],
            'required' => ['id', 'name'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Request);

        $this->assertSame(['name'], $result['required']);
    }

    #[Test]
    public function request_context_write_only_property_is_not_forbidden(): void
    {
        // writeOnly is allowed in requests — it should pass through.
        $schema = [
            'type' => 'object',
            'properties' => [
                'password' => ['type' => 'string', 'writeOnly' => true],
            ],
            'required' => ['password'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Request);

        $this->assertSame(['type' => 'string'], $result['properties']['password']);
        $this->assertSame(['password'], $result['required']);
    }

    #[Test]
    public function response_context_write_only_enforced_on_nested_properties(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'user' => [
                    'type' => 'object',
                    'properties' => [
                        'password' => ['type' => 'string', 'writeOnly' => true],
                        'name' => ['type' => 'string'],
                    ],
                    'required' => ['password', 'name'],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);

        $this->assertFalse($result['properties']['user']['properties']['password']);
        $this->assertSame(['name'], $result['properties']['user']['required']);
    }

    #[Test]
    public function v31_write_only_property_still_enforced_in_response_context(): void
    {
        // In 3.1 the keyword is Draft-07-valid and normally preserved, but Response
        // context must still reject the property from appearing in a response body.
        $schema = [
            'type' => 'object',
            'properties' => [
                'password' => ['type' => 'string', 'writeOnly' => true],
                'name' => ['type' => 'string', 'readOnly' => true],
            ],
            'required' => ['password'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1, SchemaContext::Response);

        $this->assertFalse($result['properties']['password']);
        // The non-forbidden branch keeps the Draft-07-valid keyword in 3.1.
        $this->assertTrue($result['properties']['name']['readOnly']);
        $this->assertArrayNotHasKey('required', $result);
    }

    #[Test]
    public function default_context_is_response(): void
    {
        // Default is Response so callers that don't pass a context still get
        // the response-leak guard on writeOnly properties.
        $schema = [
            'type' => 'object',
            'properties' => [
                'password' => ['type' => 'string', 'writeOnly' => true],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertFalse($result['properties']['password']);
    }

    #[Test]
    public function response_context_write_only_enforced_inside_array_items(): void
    {
        // Array-of-object is the most common list-endpoint shape. The recursion
        // into `items` must carry the context so a writeOnly property inside an
        // element is still replaced.
        $schema = [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'password' => ['type' => 'string', 'writeOnly' => true],
                ],
                'required' => ['id', 'password'],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);

        $this->assertFalse($result['items']['properties']['password']);
        $this->assertSame(['id'], $result['items']['required']);
    }

    #[Test]
    public function convert_does_not_mutate_input_schema_with_forbidden_properties(): void
    {
        // Immutability regression guard specifically for the enforcement path,
        // which writes to $schema['properties'] and $schema['required'].
        $schema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'readOnly' => true],
                'password' => ['type' => 'string', 'writeOnly' => true],
                'name' => ['type' => 'string'],
            ],
            'required' => ['id', 'password', 'name'],
        ];
        $original = $schema;

        OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);
        OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Request);

        $this->assertSame($original, $schema);
    }

    /**
     * @param array<string, mixed> $property
     */
    #[Test]
    #[DataProvider('provideMarker_inside_combiner_childCases')]
    public function marker_inside_combiner_child(array $property, bool $forbidden): void
    {
        $schema = ['type' => 'object', 'properties' => ['password' => $property], 'required' => ['password']];

        foreach ([OpenApiVersion::V3_0, OpenApiVersion::V3_1] as $version) {
            $response = OpenApiSchemaConverter::convert($schema, $version, SchemaContext::Response);
            $request = OpenApiSchemaConverter::convert($schema, $version, SchemaContext::Request);

            $this->assertSame($forbidden, $response['properties']['password'] === false, $version->value);
            $this->assertSame($forbidden, !isset($response['required']), $version->value);
            $this->assertNotFalse($request['properties']['password'], $version->value);
        }
    }

    #[Test]
    public function convert_does_not_mutate_input_schema_v31(): void
    {
        $schema = [
            'type' => 'object',
            'prefixItems' => [
                ['type' => 'string'],
            ],
            'examples' => [['key' => 'value']],
            'properties' => [
                'data' => [
                    'type' => 'object',
                    '$dynamicRef' => '#meta',
                ],
            ],
        ];
        $original = $schema;

        OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame($original, $schema);
    }

    #[Test]
    public function convert_does_not_mutate_input_schema_v31_with_sibling_items(): void
    {
        // handlePrefixItems writes `additionalItems` on the working copy
        // when `prefixItems + items` is present. Pin that the new write
        // path doesn't leak back to the caller's input array.
        $schema = [
            'type' => 'array',
            'prefixItems' => [['type' => 'string']],
            'items' => ['type' => 'boolean'],
        ];
        $original = $schema;

        OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame($original, $schema);
    }

    // ========================================
    // OAS 3.0 nullable + enum (regression)
    // ========================================

    #[Test]
    public function v30_nullable_with_enum_appends_null_to_enum(): void
    {
        // OAS 3.0 convention: `nullable: true` next to `enum: [...]` implies
        // null is also valid. The pre-fix converter only rewrote `type` and
        // left `enum` intact, causing opis to reject `null` against the enum.
        $schema = [
            'type' => 'string',
            'nullable' => true,
            'enum' => ['a', 'b'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame(['string', 'null'], $result['type']);
        $this->assertContains(null, $result['enum']);
        $this->assertCount(3, $result['enum']);
    }

    #[Test]
    public function v30_nullable_with_enum_already_containing_null_unchanged(): void
    {
        $schema = [
            'type' => 'string',
            'nullable' => true,
            'enum' => ['a', null, 'b'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        // null is already present — do not duplicate.
        $nullCount = 0;
        foreach ($result['enum'] as $value) {
            if ($value === null) {
                $nullCount++;
            }
        }
        $this->assertSame(1, $nullCount);
    }

    #[Test]
    public function v30_nullable_with_enum_and_no_type_still_appends_null(): void
    {
        // `enum` alone (no explicit `type`) is valid OAS — null still becomes
        // valid under nullable.
        $schema = [
            'nullable' => true,
            'enum' => ['a', 'b'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertContains(null, $result['enum']);
    }

    // ========================================
    // OAS 3.0 schema-level `examples` strip
    // ========================================

    #[Test]
    public function v30_examples_keyword_stripped(): void
    {
        // `examples` (the JSON Schema array form) is a Draft 2020-12 keyword
        // not understood by Draft 07. We strip it in 3.1; should also strip
        // in 3.0 for consistency since `example` (singular) is already removed.
        $schema = [
            'type' => 'string',
            'examples' => ['foo', 'bar'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertArrayNotHasKey('examples', $result);
    }

    // ========================================
    // OAS 3.1 const preserved for native 2020-12
    // ========================================

    #[Test]
    public function v31_const_is_preserved(): void
    {
        $schema = [
            'type' => 'string',
            'const' => 'fixed',
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame('fixed', $result['const']);
        $this->assertArrayNotHasKey('enum', $result);
    }

    #[Test]
    public function v31_const_null_value_is_preserved(): void
    {
        $schema = [
            'const' => null,
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertArrayHasKey('const', $result);
        $this->assertNull($result['const']);
    }

    #[Test]
    public function v31_const_and_enum_are_both_preserved(): void
    {
        $schema = [
            'enum' => ['a', 'b'],
            'const' => 'a',
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame(['a', 'b'], $result['enum']);
        $this->assertSame('a', $result['const']);
    }

    // ========================================
    // OAS 3.1 unsupported keywords (loud warning, not silent pass)
    //
    // Only `unevaluatedProperties` and `unevaluatedItems` are warned about:
    // opis Draft 06+ implements `patternProperties`, `contentMediaType`,
    // and `contentEncoding`, so warning that those are NOT enforced would
    // be misinformation.
    // ========================================

    #[Test]
    public function v31_unevaluated_properties_is_preserved_without_warning(): void
    {
        $schema = [
            'type' => 'object',
            'unevaluatedProperties' => false,
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1));
        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame([], $warnings);
        $this->assertFalse($result['unevaluatedProperties']);
    }

    #[Test]
    public function v31_unevaluated_items_is_preserved_without_warning(): void
    {
        $schema = [
            'type' => 'array',
            'unevaluatedItems' => false,
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1));
        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame([], $warnings);
        $this->assertFalse($result['unevaluatedItems']);
    }

    #[Test]
    public function pattern_properties_does_not_warn_because_opis_supports_it(): void
    {
        // Regression guard: a previous version of this converter wrongly
        // listed `patternProperties` as unsupported. opis Draft 06+ does
        // implement it (see vendor/opis/json-schema/src/Parsers/Drafts/Draft06.php),
        // so warning about it would mislead users into thinking their
        // constraint isn't enforced when it actually is.
        $schema = [
            'type' => 'object',
            'patternProperties' => ['^x-' => ['type' => 'string']],
        ];

        $captured = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            if ($errno === E_USER_WARNING) {
                $captured = $errstr;

                return true;
            }

            return false;
        });

        try {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        } finally {
            restore_error_handler();
        }

        $this->assertNull($captured, 'patternProperties is supported by opis — must not warn');
    }

    #[Test]
    public function content_media_type_and_encoding_do_not_warn(): void
    {
        // Same as above: opis Draft 06+ implements both keywords.
        $schema = [
            'type' => 'string',
            'contentMediaType' => 'application/json',
            'contentEncoding' => 'base64',
        ];

        $captured = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            if ($errno === E_USER_WARNING) {
                $captured = $errstr;

                return true;
            }

            return false;
        });

        try {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        } finally {
            restore_error_handler();
        }

        $this->assertNull($captured, 'contentMediaType / contentEncoding are supported — must not warn');
    }

    #[Test]
    public function content_keywords_of_an_encoding_opis_cannot_decode_are_dropped(): void
    {
        // Issue #980: opis' Draft 06/07 keyword throws on an encoding it cannot
        // decode; the encoding is an annotation then, as in 2019-09+.
        $schema = ['type' => 'string', 'contentEncoding' => 'base32', 'contentMediaType' => 'application/json'];

        foreach ([OpenApiVersion::V3_0, OpenApiVersion::V3_1] as $version) {
            $converted = OpenApiSchemaConverter::convert($schema, $version);

            $this->assertArrayNotHasKey('contentEncoding', $converted);
            $this->assertArrayNotHasKey('contentMediaType', $converted);
        }
    }

    #[Test]
    public function content_keywords_of_an_encoding_opis_decodes_are_kept(): void
    {
        foreach (['base64', 'BASE64', 'binary', 'quoted-printable'] as $encoding) {
            $schema = ['type' => 'string', 'contentEncoding' => $encoding, 'contentMediaType' => 'application/json'];

            $this->assertSame($schema + ['$schema' => OpenApiSchemaDialect::DRAFT_07], OpenApiSchemaConverter::convert($schema));
        }
    }

    #[Test]
    public function repeated_v31_native_keyword_calls_do_not_warn(): void
    {
        // Avoid log spam: warn once per process for a given keyword, not per
        // call. The schema converter keeps an internal seen-set.
        // (setUp() already reset the state.)
        $schema = [
            'type' => 'object',
            'unevaluatedProperties' => false,
        ];

        $count = 0;
        set_error_handler(static function (int $errno) use (&$count): bool {
            if ($errno === E_USER_WARNING) {
                $count++;

                return true;
            }

            return false;
        });

        try {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(0, $count);
    }

    #[Test]
    public function multiple_v31_native_keywords_do_not_warn(): void
    {
        // The dedup is per-keyword, not per-call. A schema declaring two
        // unsupported keywords at once must surface two distinct warnings.
        $schema = [
            'type' => 'object',
            'unevaluatedProperties' => false,
            'unevaluatedItems' => false,
        ];

        $captured = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            if ($errno === E_USER_WARNING) {
                $captured[] = $errstr;

                return true;
            }

            return false;
        });

        try {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $captured);
    }

    #[Test]
    public function unevaluated_properties_emits_warning_for_oas_3_0_too(): void
    {
        // unevaluatedProperties is a 2019-09 keyword that doesn't normally
        // appear in 3.0 specs but can in hand-rolled or generated specs that
        // mix dialects. The fix must run for both versions.
        $schema = [
            'type' => 'object',
            'unevaluatedProperties' => false,
        ];

        $captured = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            if ($errno === E_USER_WARNING) {
                $captured = $errstr;

                return true;
            }

            return false;
        });

        try {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);
        } finally {
            restore_error_handler();
        }

        $this->assertNotNull($captured);
        $this->assertStringContainsString('unevaluatedProperties', (string) $captured);
    }

    // ========================================
    // dependentSchemas / dependentRequired silent-ignore warning (#216)
    // opis Draft 07 does not register either 2019-09 keyword, so the
    // property-dependency constraint is dropped wholesale and no error
    // surfaces. The warning makes that silent bypass loud.
    // ========================================

    #[Test]
    public function v31_dependent_schemas_is_preserved_without_warning(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['creditCard' => ['type' => 'string']],
            'dependentSchemas' => [
                'creditCard' => [
                    'type' => 'object',
                    'required' => ['cvv'],
                ],
            ],
        ];

        $warnings = $this->captureWarnings(static function () use ($schema): void {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
    }

    #[Test]
    public function v31_dependent_required_is_preserved_without_warning(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'creditCard' => ['type' => 'string'],
                'cvv' => ['type' => 'string'],
            ],
            'dependentRequired' => ['creditCard' => ['cvv']],
        ];

        $warnings = $this->captureWarnings(static function () use ($schema): void {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
    }

    #[Test]
    public function dependent_keywords_emit_warning_for_oas_3_0_too(): void
    {
        // Both keywords are 2019-09 but can appear in hand-rolled or
        // generated 3.0 specs that mix dialects. The warning must run for
        // both versions, mirroring the unevaluated* handling.
        $schema = [
            'type' => 'object',
            'dependentRequired' => ['creditCard' => ['cvv']],
        ];

        $warnings = $this->captureWarnings(static function () use ($schema): void {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);
        });

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('dependentRequired', $warnings[0]);
    }

    #[Test]
    public function v31_dependent_keywords_do_not_warn(): void
    {
        // Per-keyword dedup: a schema declaring both keywords at once must
        // surface two distinct warnings, each pointing the user at the
        // Draft 07 equivalent (if/then/else).
        $schema = [
            'type' => 'object',
            'dependentSchemas' => [
                'creditCard' => ['type' => 'object', 'required' => ['cvv']],
            ],
            'dependentRequired' => ['billingAddress' => ['country']],
        ];

        $warnings = $this->captureWarnings(static function () use ($schema): void {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
    }

    #[Test]
    public function repeated_v31_dependent_keyword_calls_do_not_warn(): void
    {
        // Core "one-shot per keyword per process" contract: three convert()
        // calls must still surface only one warning. A single-call test
        // cannot tell correct dedup apart from no dedup at all.
        // (setUp() already reset the seen-set.)
        $schema = [
            'type' => 'object',
            'dependentRequired' => ['creditCard' => ['cvv']],
        ];

        $warnings = $this->captureWarnings(static function () use ($schema): void {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
    }

    #[Test]
    public function nested_v31_dependent_keyword_does_not_warn(): void
    {
        // The warning fires from convertInPlace(), which recurses into every
        // subschema position. Real specs almost always carry these keywords
        // on nested model definitions, not the root — pin that the warning
        // reaches a keyword buried inside `properties`.
        $schema = [
            'type' => 'object',
            'properties' => [
                'payment' => [
                    'type' => 'object',
                    'dependentSchemas' => [
                        'creditCard' => ['type' => 'object', 'required' => ['cvv']],
                    ],
                ],
            ],
        ];

        $warnings = $this->captureWarnings(static function () use ($schema): void {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
    }

    #[Test]
    public function schema_without_dependent_keywords_emits_no_warning(): void
    {
        // Guard against a false positive: a schema declaring neither keyword
        // must stay silent, so the warning keeps signalling something real.
        $schema = [
            'type' => 'object',
            'properties' => [
                'creditCard' => ['type' => 'string'],
                'cvv' => ['type' => 'string'],
            ],
            'required' => ['creditCard'],
        ];

        $warnings = $this->captureWarnings(static function () use ($schema): void {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
    }

    // ========================================
    // discriminator.mapping enforcement via if/then lowering (#262)
    // ========================================

    #[Test]
    public function discriminator_with_mapping_lowers_to_if_then_when_enforced(): void
    {
        // With enforcement on, discriminator + mapping is rewritten into an
        // allOf of an unknown-value guard plus one if/then per mapping value,
        // so the discriminator value actually steers validation toward a single
        // branch — the gap #147's warning only narrated, now closed.
        $root = ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['meow'], 'properties' => ['meow' => ['type' => 'boolean']]],
            'Dog' => ['type' => 'object', 'required' => ['bark'], 'properties' => ['bark' => ['type' => 'boolean']]],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => [
                    'cat' => '#/components/schemas/Cat',
                    'dog' => '#/components/schemas/Dog',
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, $this->enforcing($root));

        $this->assertArrayNotHasKey('discriminator', $result);
        $this->assertArrayHasKey('allOf', $result);
        $this->assertCount(3, $result['allOf']);
        // [0] unknown-value guard: property present and one of the mapping keys.
        $this->assertSame(['kind' => ['enum' => ['cat', 'dog']]], $result['allOf'][0]['properties']);
        $this->assertSame(['kind'], $result['allOf'][0]['required']);
        // [1]/[2] per-value if/then routing to the resolved subtype.
        $this->assertSame(['kind' => ['enum' => ['cat']]], $result['allOf'][1]['if']['properties']);
        $this->assertSame(['kind'], $result['allOf'][1]['if']['required']);
        $this->assertSame(['meow'], $result['allOf'][1]['then']['required']);
        $this->assertSame(['kind' => ['enum' => ['dog']]], $result['allOf'][2]['if']['properties']);
        $this->assertSame(['bark'], $result['allOf'][2]['then']['required']);
    }

    #[Test]
    public function discriminator_mapping_accepts_bare_schema_name_shorthand(): void
    {
        // OAS allows a mapping value to be a bare schema name, shorthand for
        // `#/components/schemas/{name}`.
        $root = ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['meow']],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => 'Cat']],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, $this->enforcing($root));

        $this->assertSame(['meow'], $result['allOf'][1]['then']['required']);
    }

    #[Test]
    public function openapi_32_discriminator_default_mapping_lowers_missing_and_unknown_branch(): void
    {
        $root = ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['meow']],
            'Other' => ['type' => 'object', 'required' => ['name']],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['cat' => 'Cat'],
                'defaultMapping' => 'Other',
            ],
        ];

        $result = OpenApiSchemaConverter::convert(
            $schema,
            OpenApiVersion::V3_2,
            SchemaContext::Response,
            $this->enforcing($root),
        );

        $this->assertSame(['kind' => ['enum' => ['cat']]], $result['allOf'][0]['if']['not']['properties']);
        $this->assertSame(['name'], $result['allOf'][0]['then']['required']);
        $this->assertSame(['meow'], $result['allOf'][1]['then']['required']);
    }

    #[Test]
    public function openapi_32_default_mapping_runs_after_implicit_schema_name_mapping(): void
    {
        $root = OpenApiRefResolver::resolve([
            'components' => ['schemas' => [
                'Cat' => ['type' => 'object', 'required' => ['meow']],
                'Dog' => ['type' => 'object', 'required' => ['bark']],
                'Other' => ['type' => 'object', 'required' => ['other']],
            ]],
            'schema' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/Cat'],
                    ['$ref' => '#/components/schemas/Dog'],
                    ['$ref' => '#/components/schemas/Other'],
                ],
                'discriminator' => [
                    'propertyName' => 'kind',
                    'mapping' => ['doggo' => 'Dog'],
                    'defaultMapping' => 'Other',
                ],
            ],
        ]);

        $lowered = OpenApiSchemaConverter::convert(
            $root['schema'],
            OpenApiVersion::V3_2,
            SchemaContext::Response,
            $this->enforcing($root),
        );
        $runner = new SchemaValidatorRunner(20);
        $schemaObject = ObjectConverter::convert($lowered);

        $this->assertSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert((object) ['kind' => 'Cat', 'meow' => true])),
            'an implicit Cat mapping must be selected before defaultMapping',
        );
        $this->assertSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert((object) ['kind' => 'doggo', 'bark' => true])),
            'an explicit mapping must continue to override the implicit schema name',
        );
        $this->assertSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert((object) ['kind' => 'unknown', 'other' => true])),
            'an unmapped value must use defaultMapping',
        );
        $this->assertNotSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert((object) ['kind' => 'Cat', 'other' => true])),
            'a known implicit value must not be routed to defaultMapping',
        );
    }

    #[Test]
    public function openapi_32_default_mapping_without_explicit_mapping_warns(): void
    {
        $root = ['components' => ['schemas' => [
            'Other' => ['type' => 'object', 'required' => ['name']],
        ]]];

        $warnings = $this->captureWarnings(fn() => OpenApiSchemaConverter::convert(
            [
                'type' => 'object',
                'discriminator' => [
                    'propertyName' => 'kind',
                    'defaultMapping' => 'Other',
                ],
            ],
            OpenApiVersion::V3_2,
            SchemaContext::Response,
            $this->enforcing($root),
        ));

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('[OpenAPI 3.2 discriminator]', $warnings[0]);
    }

    #[Test]
    public function openapi_32_malformed_default_mapping_throws_when_enforced(): void
    {
        $this->expectException(MalformedDiscriminatorException::class);
        $this->expectExceptionMessage('discriminator.defaultMapping');

        OpenApiSchemaConverter::convert(
            ['discriminator' => ['propertyName' => 'kind', 'defaultMapping' => 42]],
            OpenApiVersion::V3_2,
            SchemaContext::Response,
            $this->enforcing(['components' => ['schemas' => []]]),
        );
    }

    #[Test]
    public function discriminator_then_subschema_is_recursively_converted(): void
    {
        // The resolved subtype is raw OAS and must itself be lowered — a 3.0
        // `nullable` inside it becomes a type array, not survive untouched.
        $root = ['components' => ['schemas' => [
            'Cat' => [
                'type' => 'object',
                'required' => ['meow'],
                'properties' => ['meow' => ['type' => 'string', 'nullable' => true]],
            ],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat']],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, $this->enforcing($root));

        $then = $result['allOf'][1]['then'];
        $this->assertSame(['string', 'null'], $then['properties']['meow']['type']);
        $this->assertArrayNotHasKey('nullable', $then['properties']['meow']);
    }

    #[Test]
    public function discriminator_with_sibling_oneof_is_preserved(): void
    {
        // When discriminator accompanies a oneOf, the union survives and the
        // lowered branches are appended alongside it (body must satisfy both).
        $root = ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['meow']],
        ]]];
        $schema = [
            'oneOf' => [['type' => 'object']],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat']],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, $this->enforcing($root));

        $this->assertArrayHasKey('oneOf', $result);
        $this->assertArrayHasKey('allOf', $result);
        $this->assertCount(2, $result['allOf']); // guard + cat branch
    }

    #[Test]
    public function discriminator_self_referential_cycle_terminates_and_degrades(): void
    {
        // Eager $ref inlining means a subtype re-contains the base discriminator
        // (RsaJsonWebKey = allOf:[{inlined base}, {required:[n,e]}]). The
        // recursion guard strips the re-appearing discriminator instead of
        // re-lowering it — terminating without blow-up.
        $baseDiscriminator = [
            'propertyName' => 'kty',
            'mapping' => ['RSA' => '#/components/schemas/Rsa', 'EC' => '#/components/schemas/Ec'],
        ];
        $inlinedBase = [
            'type' => 'object',
            'required' => ['kty'],
            'properties' => ['kty' => ['enum' => ['RSA', 'EC']]],
            'discriminator' => $baseDiscriminator,
        ];
        $root = ['components' => ['schemas' => [
            'Rsa' => ['allOf' => [$inlinedBase, ['type' => 'object', 'required' => ['n', 'e']]]],
            'Ec' => ['allOf' => [$inlinedBase, ['type' => 'object', 'required' => ['crv', 'x', 'y']]]],
        ]]];
        $schema = [
            'type' => 'object',
            'required' => ['kty'],
            'properties' => ['kty' => ['enum' => ['RSA', 'EC']]],
            'discriminator' => $baseDiscriminator,
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, $this->enforcing($root));

        // Top level lowered, both branches present.
        $this->assertCount(3, $result['allOf']);
        // The RSA branch's resolved subtype: its inlined base discriminator was
        // stripped (no re-lowering), leaving the required[n,e] constraint.
        $rsaThen = $result['allOf'][1]['then'];
        $this->assertArrayNotHasKey('discriminator', $rsaThen['allOf'][0]);
        $this->assertSame(['n', 'e'], $rsaThen['allOf'][1]['required']);
    }

    #[Test]
    public function discriminator_enforced_lowering_rejects_lying_body_via_opis(): void
    {
        // End-to-end: the lowered schema, run through opis, fails a body that
        // lies about its type (the issue #262 motivating case) and passes a
        // truthful one.
        $root = ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['meow'], 'properties' => ['meow' => ['type' => 'boolean']]],
            'Dog' => ['type' => 'object', 'required' => ['bark'], 'properties' => ['bark' => ['type' => 'boolean']]],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['cat' => '#/components/schemas/Cat', 'dog' => '#/components/schemas/Dog'],
            ],
        ];
        $lowered = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, $this->enforcing($root));

        $runner = new SchemaValidatorRunner(20);
        $schemaObject = ObjectConverter::convert($lowered);

        $this->assertSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert((object) ['kind' => 'cat', 'meow' => true])),
            'a truthful cat body must validate',
        );
        $this->assertNotSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert((object) ['kind' => 'cat', 'bark' => true])),
            'a body claiming kind=cat but carrying Dog-only fields must fail',
        );
        $this->assertNotSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert((object) ['kind' => 'fish', 'meow' => true])),
            'an unknown discriminator value must fail the guard',
        );
    }

    #[Test]
    public function discriminator_nested_distinct_discriminators_both_lower(): void
    {
        // Regression for the recursion-guard signature: a nested discriminator
        // that shares the outer's propertyName AND key set but maps to DIFFERENT
        // targets must still be lowered (not stripped as a false self-reference).
        // The signature folds in the resolved targets so the two do not collide.
        $root = ['components' => ['schemas' => [
            'OuterA' => [
                'type' => 'object',
                'discriminator' => [
                    'propertyName' => 'type',
                    'mapping' => ['a' => '#/components/schemas/Inner1', 'b' => '#/components/schemas/Inner2'],
                ],
            ],
            'OuterB' => ['type' => 'object'],
            'Inner1' => ['type' => 'object', 'required' => ['i1']],
            'Inner2' => ['type' => 'object', 'required' => ['i2']],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => [
                'propertyName' => 'type',
                'mapping' => ['a' => '#/components/schemas/OuterA', 'b' => '#/components/schemas/OuterB'],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, $this->enforcing($root));

        // The "a" branch routes to OuterA, whose OWN (distinct) discriminator
        // must be lowered — not stripped — because its signature differs.
        $outerAThen = $result['allOf'][1]['then'];
        $this->assertArrayNotHasKey('discriminator', $outerAThen);
        $this->assertArrayHasKey('allOf', $outerAThen, 'nested distinct discriminator must be lowered, not stripped');
        $this->assertSame(['i1'], $outerAThen['allOf'][1]['then']['required']);
        $this->assertSame(['i2'], $outerAThen['allOf'][2]['then']['required']);
    }

    #[Test]
    public function discriminator_with_mapping_not_enforced_with_root_strips(): void
    {
        // The off path with a POPULATED root (the production "user set the flag
        // off" shape, distinct from the empty-root disabled() sentinel):
        // discriminator is stripped, nothing is lowered.
        $root = ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['meow']],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat']],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, new DiscriminatorContext($root, false));

        $this->assertArrayNotHasKey('discriminator', $result);
        $this->assertArrayNotHasKey('allOf', $result);
    }

    #[Test]
    public function discriminator_nullable_base_rejects_null_body_via_opis(): void
    {
        // Documented contract: a 3.0 `nullable` base carrying a discriminator
        // enforces the discriminated-object branch — a `null` body fails the
        // lowered guard (which requires the discriminator property).
        $root = ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['meow'], 'properties' => ['meow' => ['type' => 'boolean']]],
        ]]];
        $schema = [
            'type' => 'object',
            'nullable' => true,
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat']],
        ];
        $lowered = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response, $this->enforcing($root));

        $runner = new SchemaValidatorRunner(20);
        $schemaObject = ObjectConverter::convert($lowered);

        $this->assertNotSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert(null)),
            'a null body must fail the discriminated-object branch',
        );
        $this->assertSame(
            [],
            self::groupedErrors($runner, $schemaObject, ObjectConverter::convert((object) ['kind' => 'cat', 'meow' => true])),
            'a valid cat body still validates',
        );
    }

    #[Test]
    public function discriminator_with_mapping_not_enforced_strips_without_warning(): void
    {
        // Default (no DiscriminatorContext) / disabled gate: discriminator is
        // stripped silently — the historical behaviour, now without the warning
        // (which was fatal under Laravel's error handler, #262).
        $schema = [
            'oneOf' => [['type' => 'object']],
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['cat' => '#/components/schemas/Cat'],
            ],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));
        $result = OpenApiSchemaConverter::convert($schema);

        $this->assertSame([], $warnings, 'no warning when not enforcing');
        $this->assertArrayNotHasKey('discriminator', $result);
        $this->assertArrayNotHasKey('allOf', $result, 'no lowering when not enforcing');
    }

    #[Test]
    public function discriminator_without_mapping_does_not_warn(): void
    {
        // Bare discriminator (propertyName only, no mapping) is just a
        // documentation hint — there is no "branch routing" semantics to
        // silently lose. Must not warn, otherwise users get noise for
        // spec-correct usage.
        $schema = [
            'oneOf' => [
                ['type' => 'object'],
                ['type' => 'object'],
            ],
            'discriminator' => [
                'propertyName' => 'kind',
            ],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

        $this->assertSame([], $warnings, 'discriminator without mapping must not warn');
    }

    #[Test]
    public function discriminator_with_empty_mapping_does_not_warn(): void
    {
        // `mapping: {}` is functionally equivalent to no mapping — nothing
        // to silently route, nothing to warn about.
        $schema = [
            'oneOf' => [['type' => 'object']],
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => [],
            ],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

        $this->assertSame([], $warnings);
    }

    #[Test]
    public function discriminator_missing_property_name_throws_when_enforced(): void
    {
        $this->expectException(MalformedDiscriminatorException::class);
        $this->expectExceptionMessage("'discriminator.propertyName'");

        OpenApiSchemaConverter::convert(
            ['discriminator' => ['mapping' => ['a' => '#/components/schemas/A']]],
            OpenApiVersion::V3_0,
            SchemaContext::Response,
            $this->enforcing(['components' => ['schemas' => ['A' => ['type' => 'object']]]]),
        );
    }

    #[Test]
    public function discriminator_non_string_property_name_throws_when_enforced(): void
    {
        $this->expectException(MalformedDiscriminatorException::class);

        OpenApiSchemaConverter::convert(
            ['discriminator' => ['propertyName' => 42, 'mapping' => ['a' => '#/components/schemas/A']]],
            OpenApiVersion::V3_0,
            SchemaContext::Response,
            $this->enforcing(['components' => ['schemas' => ['A' => ['type' => 'object']]]]),
        );
    }

    #[Test]
    public function discriminator_non_array_mapping_throws_when_enforced(): void
    {
        $this->expectException(MalformedDiscriminatorException::class);
        $this->expectExceptionMessage("'discriminator.mapping'");

        OpenApiSchemaConverter::convert(
            ['discriminator' => ['propertyName' => 'kind', 'mapping' => 'not-an-array']],
            OpenApiVersion::V3_0,
            SchemaContext::Response,
            $this->enforcing(['components' => ['schemas' => []]]),
        );
    }

    #[Test]
    public function discriminator_non_string_mapping_value_throws_when_enforced(): void
    {
        $this->expectException(MalformedDiscriminatorException::class);
        $this->expectExceptionMessage('discriminator.mapping[cat]');

        OpenApiSchemaConverter::convert(
            ['discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => 123]]],
            OpenApiVersion::V3_0,
            SchemaContext::Response,
            $this->enforcing(['components' => ['schemas' => []]]),
        );
    }

    #[Test]
    public function discriminator_unresolvable_pointer_throws_when_enforced(): void
    {
        $this->expectException(MalformedDiscriminatorException::class);
        $this->expectExceptionMessage('does not resolve');

        OpenApiSchemaConverter::convert(
            ['discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Missing']]],
            OpenApiVersion::V3_0,
            SchemaContext::Response,
            $this->enforcing(['components' => ['schemas' => []]]),
        );
    }

    #[Test]
    public function discriminator_non_object_target_throws_when_enforced(): void
    {
        $this->expectException(MalformedDiscriminatorException::class);
        $this->expectExceptionMessage('must reference a schema object');

        OpenApiSchemaConverter::convert(
            ['discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat']]],
            OpenApiVersion::V3_0,
            SchemaContext::Response,
            $this->enforcing(['components' => ['schemas' => ['Cat' => 'not-a-schema']]]),
        );
    }

    // ========================================
    // Unknown format silent-pass warning (#151)
    // ========================================

    #[Test]
    public function unknown_format_emits_warning(): void
    {
        // opis silently accepts unknown format values regardless of data,
        // so `format: emial` (typo) would pass any string. Pin that the
        // converter surfaces this as a loud signal.
        $schema = ['type' => 'string', 'format' => 'emial'];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("format 'emial'", $warnings[0]);
        $this->assertStringContainsString('not in opis', $warnings[0]);
    }

    #[Test]
    public function known_opis_formats_do_not_warn(): void
    {
        // Regression guard: every format opis Draft 06+ actually validates
        // must be silent. A future trim of the allowlist would surface here
        // as a noisy warning for spec-correct usage.
        $known = [
            'date', 'time', 'date-time', 'duration',
            'uri', 'uri-reference', 'uri-template', 'iri', 'iri-reference',
            'regex', 'ipv4', 'ipv6', 'hostname', 'idn-hostname',
            'uuid', 'email', 'idn-email',
            'json-pointer', 'relative-json-pointer',
        ];

        foreach ($known as $format) {
            OpenApiSchemaConverter::resetWarningStateForTesting();
            $schema = ['type' => 'string', 'format' => $format];

            $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

            $this->assertSame([], $warnings, "format '{$format}' is opis-supported and must not warn");
        }
    }

    #[Test]
    public function names_of_the_openapi_format_registry_do_not_warn(): void
    {
        // https://spec.openapis.org/registry/format/ on 2026-12-28.
        $registry = explode(' ', 'base64url binary byte char commonmark date date-time date-time-local decimal decimal128 double '
            . 'double-int duration email float hostname html http-date idn-email idn-hostname int16 int32 '
            . 'int64 int8 ipv4 ipv4-cidr ipv6 ipv6-cidr iri iri-reference json-pointer language media-range '
            . 'password regex relative-json-pointer sf-binary sf-boolean sf-decimal sf-integer sf-string '
            . 'sf-token time time-local uint16 uint32 uint64 uint8 unixtime uri uri-reference uri-template '
            . 'uuid');
        $this->assertCount(53, $registry);

        foreach ($registry as $format) {
            OpenApiSchemaConverter::resetWarningStateForTesting();
            $schema = ['type' => 'string', 'format' => $format];

            $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

            $this->assertSame([], $warnings, "registered format '{$format}' must not warn");
        }
    }

    #[Test]
    public function unknown_format_warns_once_per_format_value(): void
    {
        // Dedup is per format value, not per call. Two calls referencing the
        // same typo fire one warning; two distinct typos fire two.
        $count = 0;
        set_error_handler(static function (int $errno, string $errstr) use (&$count): bool {
            if ($errno === E_USER_WARNING && str_contains($errstr, "format '")) {
                $count++;

                return true;
            }

            return false;
        });

        try {
            OpenApiSchemaConverter::convert(['type' => 'string', 'format' => 'emial']);
            OpenApiSchemaConverter::convert(['type' => 'string', 'format' => 'emial']);
            OpenApiSchemaConverter::convert(['type' => 'string', 'format' => 'urll']);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(2, $count, 'two distinct unknown formats expected to fire two warnings');
    }

    #[Test]
    public function unknown_format_inside_nested_property_warns(): void
    {
        // Format keywords are most often nested inside `properties.X`. The
        // recursive descent in convertInPlace must reach them; pin that an
        // unknown format on a nested property triggers the warning, not just
        // a top-level one.
        $schema = [
            'type' => 'object',
            'properties' => [
                'contact' => ['type' => 'string', 'format' => 'phone'],
            ],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("format 'phone'", $warnings[0]);
    }

    #[Test]
    public function unknown_format_inside_array_items_warns(): void
    {
        // `convertInPlace` recurses into `items` (single-subschema form). A
        // typo'd format buried in an array element schema must reach the
        // walker, otherwise a refactor of the recursion paths could silently
        // regress this layer without any test catching it.
        $schema = [
            'type' => 'array',
            'items' => ['type' => 'string', 'format' => 'phone'],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("format 'phone'", $warnings[0]);
    }

    #[Test]
    public function unknown_format_inside_oneof_branch_warns(): void
    {
        // Polymorphic schemas commonly hide format declarations inside
        // `oneOf` / `anyOf` / `allOf` branches. Pin that the recursion
        // reaches them — otherwise typo'd formats inside polymorphic specs
        // (the most common hand-rolled spec shape) silently pass.
        $schema = [
            'oneOf' => [
                ['type' => 'string', 'format' => 'phone'],
                ['type' => 'integer'],
            ],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("format 'phone'", $warnings[0]);
    }

    #[Test]
    public function unknown_format_inside_additional_properties_warns(): void
    {
        // `additionalProperties` as a typed subschema is the canonical
        // extension-fields shape. Format keywords there commonly come
        // through code-generated specs and rarely get human review.
        $schema = [
            'type' => 'object',
            'additionalProperties' => ['type' => 'string', 'format' => 'phone'],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("format 'phone'", $warnings[0]);
    }

    #[Test]
    public function discriminator_with_non_array_mapping_is_stripped_when_not_enforced(): void
    {
        // Without enforcement the discriminator is stripped before its mapping
        // is ever inspected, so even a malformed `mapping` is tolerated
        // silently — the throw path is reserved for the enforced gate (see
        // discriminator_non_array_mapping_throws_when_enforced).
        $schema = [
            'oneOf' => [['type' => 'object']],
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => 'not-an-array',
            ],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));
        $result = OpenApiSchemaConverter::convert($schema);

        $this->assertSame([], $warnings);
        $this->assertArrayNotHasKey('discriminator', $result);
    }

    #[Test]
    public function native_keyword_does_not_warn_while_discriminator_is_stripped_when_not_enforced(): void
    {
        // `unevaluatedProperties` (Draft 07 doesn't implement) still warns, but
        // `discriminator.mapping` no longer does — it is lowered when enforced
        // and otherwise stripped silently (#262). So exactly one warning fires
        // here, and it is the unevaluatedProperties one.
        $schema = [
            'type' => 'object',
            'unevaluatedProperties' => false,
            'oneOf' => [['type' => 'object']],
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['a' => '#/components/schemas/A'],
            ],
        ];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1));

        $this->assertSame([], $warnings);
    }

    #[Test]
    public function non_string_format_value_emits_malformed_warning(): void
    {
        // `format: 42` (or any non-string) is a malformed spec per OAS 3.x
        // §4.7. opis would silently swallow it; the converter surfaces the
        // defect with its own malformed-format warning so spec authors are
        // pushed to fix the type.
        $schema = ['type' => 'string', 'format' => 42];

        $warnings = $this->captureWarnings(static fn() => OpenApiSchemaConverter::convert($schema));

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("'format' must be a string", $warnings[0]);
        $this->assertStringContainsString('int', $warnings[0]);
    }

    // ========================================
    // $schema selection
    // ========================================

    #[Test]
    public function v31_schema_keyword_is_preserved(): void
    {
        // OAS 3.1 lets a spec author override the JSON Schema dialect via
        // `$schema` on an inline schema. If we keep that declaration, opis
        // will re-interpret our (already-lowered-to-Draft-07) schema under
        // 2020-12 and reject the array-form `items` we emit for prefixItems.
        // Strip `$schema` so the SchemaValidatorRunner's Draft 07 default
        // is the dialect that actually applies.
        $schema = [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $result['$schema']);
    }

    #[Test]
    public function v30_schema_keyword_is_normalized_to_draft_07(): void
    {
        // 3.0 specs rarely declare `$schema`, but if they do, the same
        // alignment concern applies — strip it.
        $schema = [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'string',
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame('http://json-schema.org/draft-07/schema#', $result['$schema']);
    }

    #[Test]
    public function nested_schema_keyword_is_preserved(): void
    {
        // Recursion guard: $schema declared on an inner subschema must
        // also be stripped, not just the root.
        $schema = [
            'type' => 'object',
            'properties' => [
                'nested' => [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'array',
                    'prefixItems' => [['type' => 'string']],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame(
            'https://json-schema.org/draft/2020-12/schema',
            $result['properties']['nested']['$schema'],
        );
    }

    // ========================================
    // OAS 3.1 examples-still-stripped (regression guard)
    // ========================================

    #[Test]
    public function v31_examples_keyword_still_stripped(): void
    {
        // `examples` was moved from DRAFT_2020_12_KEYS into OPENAPI_COMMON_KEYS.
        // The 3.1 path therefore reaches it through a different code branch
        // than before. Pin the behaviour explicitly so a future refactor
        // doesn't accidentally remove it from OPENAPI_COMMON_KEYS thinking
        // it is a 3.1-only concern (and breaks 3.0 too).
        $schema = [
            'type' => 'string',
            'examples' => ['foo', 'bar'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertArrayNotHasKey('examples', $result);
    }

    // ========================================
    // Recursion: handlers must apply at every depth
    // ========================================

    #[Test]
    public function v30_nullable_with_enum_appended_recursively_in_nested_property(): void
    {
        // Regression guard: handleNullable() runs on the outer schema only at
        // the outermost convert(), but convertInPlace recurses through
        // properties/items, so each subschema's nullable+enum should receive
        // the same treatment at its own level.
        $schema = [
            'type' => 'object',
            'properties' => [
                'status' => [
                    'type' => 'string',
                    'nullable' => true,
                    'enum' => ['active', 'inactive'],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertContains(null, $result['properties']['status']['enum']);
    }

    #[Test]
    public function v30_nullable_with_enum_appended_recursively_in_array_items(): void
    {
        $schema = [
            'type' => 'array',
            'items' => [
                'type' => 'string',
                'nullable' => true,
                'enum' => ['a', 'b'],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertContains(null, $result['items']['enum']);
    }

    #[Test]
    public function v31_const_preserved_recursively_in_nested_property(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'kind' => [
                    'const' => 'pet',
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame('pet', $result['properties']['kind']['const']);
    }

    #[Test]
    public function v31_const_preserved_recursively_in_array_items(): void
    {
        $schema = [
            'type' => 'array',
            'items' => [
                'const' => 'fixed',
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame('fixed', $result['items']['const']);
    }

    // ========================================
    // Recursion: extended subschema positions (#214)
    // ----------------------------------------
    // convertInPlace must descend into every JSON-Schema subschema position
    // opis Draft 07 honours — otherwise OAS-only / 2020-12-only keywords
    // (nullable, readOnly/writeOnly, prefixItems, const, …) nested inside
    // them survive untouched and opis silently ignores them. Issue #214
    // identified five gaps: if/then/else, patternProperties, propertyNames,
    // contains, and dependentSchemas. The tests below pin each gap closed.
    // ========================================

    #[Test]
    public function v30_nullable_inside_pattern_properties_is_lowered(): void
    {
        $schema = [
            'type' => 'object',
            'patternProperties' => [
                '^x-' => ['type' => 'string', 'nullable' => true],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame(['string', 'null'], $result['patternProperties']['^x-']['type']);
        $this->assertArrayNotHasKey('nullable', $result['patternProperties']['^x-']);
    }

    #[Test]
    public function v30_nullable_inside_property_names_is_lowered(): void
    {
        // propertyNames values validate object keys, which are always
        // strings — `nullable` is semantically nonsensical here. The test
        // intentionally exercises a degenerate input to pin the structural
        // descent: it confirms convertInPlace reaches propertyNames at all.
        $schema = [
            'type' => 'object',
            'propertyNames' => ['type' => 'string', 'nullable' => true],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame(['string', 'null'], $result['propertyNames']['type']);
        $this->assertArrayNotHasKey('nullable', $result['propertyNames']);
    }

    #[Test]
    public function v30_nullable_inside_if_branch_is_lowered(): void
    {
        // The `if` schema drives branch selection; an unconverted nullable
        // here would fail opis Draft 07 type matching and silently choose
        // the wrong branch.
        $schema = [
            'if' => ['type' => 'string', 'nullable' => true],
            'then' => ['type' => 'object'],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0);

        $this->assertSame(['string', 'null'], $result['if']['type']);
        $this->assertArrayNotHasKey('nullable', $result['if']);
    }

    #[Test]
    public function v31_prefix_items_inside_then_is_preserved(): void
    {
        // Bug 1 from issue #214: prefixItems nested inside `then` was not
        // recognised by opis Draft 07 (which only registers prefixItems on
        // Draft 2020-12). The lowering must happen at every depth.
        $schema = [
            'if' => ['properties' => ['kind' => ['const' => 'tuple']], 'required' => ['kind']],
            'then' => [
                'properties' => [
                    'data' => [
                        'type' => 'array',
                        'prefixItems' => [['type' => 'string'], ['type' => 'integer']],
                    ],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame(
            [['type' => 'string'], ['type' => 'integer']],
            $result['then']['properties']['data']['prefixItems'],
        );
    }

    #[Test]
    public function v31_prefix_items_inside_contains_is_preserved(): void
    {
        $schema = [
            'type' => 'array',
            'contains' => [
                'type' => 'array',
                'prefixItems' => [['type' => 'string']],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame([['type' => 'string']], $result['contains']['prefixItems']);
    }

    #[Test]
    public function v31_const_inside_else_is_preserved(): void
    {
        $schema = [
            'if' => ['properties' => ['kind' => ['const' => 'a']]],
            'then' => ['type' => 'object'],
            'else' => [
                'properties' => [
                    'fallback' => ['type' => 'string', 'const' => 'use-default'],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame('use-default', $result['else']['properties']['fallback']['const']);
    }

    #[Test]
    public function v31_const_preserved_inside_dependent_schemas(): void
    {
        // dependentSchemas is a 2019-09 keyword; opis Draft 07 ignores the
        // outer keyword entirely, but the inner schemas should still be
        // lowered for hygiene and to stay symmetric with peer positions.
        $schema = [
            'type' => 'object',
            'dependentSchemas' => [
                'creditCard' => [
                    'properties' => [
                        'currency' => ['type' => 'string', 'const' => 'USD'],
                    ],
                ],
            ],
        ];

        // The outer `dependentSchemas` keyword triggers the #216 silent-ignore
        // warning; this test is about inner-subschema lowering. Capture the
        // warning and assert its exact count so an unexpected extra warning
        // fails the test instead of being silently absorbed.
        $result = null;
        $warnings = $this->captureWarnings(static function () use ($schema, &$result): void {
            $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
        $this->assertSame('USD', $result['dependentSchemas']['creditCard']['properties']['currency']['const']);
    }

    #[Test]
    public function response_context_write_only_inside_pattern_properties_property_becomes_false(): void
    {
        // Bug 2 from issue #214: a writeOnly subproperty nested inside a
        // patternProperties entry must be replaced with boolean `false`
        // (forbidden) in Response context, the same way top-level
        // writeOnly properties are.
        $schema = [
            'type' => 'object',
            'patternProperties' => [
                '^x-' => [
                    'type' => 'object',
                    'properties' => [
                        'secret' => ['type' => 'string', 'writeOnly' => true],
                        'public' => ['type' => 'string'],
                    ],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert(
            $schema,
            OpenApiVersion::V3_0,
            SchemaContext::Response,
        );

        $this->assertFalse($result['patternProperties']['^x-']['properties']['secret']);
        $this->assertSame(
            ['type' => 'string'],
            $result['patternProperties']['^x-']['properties']['public'],
        );
    }

    #[Test]
    public function response_context_write_only_inside_then_property_becomes_false(): void
    {
        $schema = [
            'if' => ['properties' => ['kind' => ['enum' => ['admin']]], 'required' => ['kind']],
            'then' => [
                'properties' => [
                    'admin_secret' => ['type' => 'string', 'writeOnly' => true],
                ],
            ],
        ];

        $result = OpenApiSchemaConverter::convert(
            $schema,
            OpenApiVersion::V3_0,
            SchemaContext::Response,
        );

        $this->assertFalse($result['then']['properties']['admin_secret']);
    }

    #[Test]
    public function prefix_items_inside_then_actually_rejects_tuple_violation(): void
    {
        // End-to-end regression guard for the silent contract bypass from
        // issue #214: feed the converted schema through opis via the runner
        // and confirm a violating payload is actually surfaced as an error.
        $runner = new SchemaValidatorRunner(20);
        $schema = OpenApiSchemaConverter::convert(
            [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string'],
                    'data' => ['type' => 'array'],
                ],
                'if' => ['properties' => ['kind' => ['const' => 'tuple']], 'required' => ['kind']],
                'then' => [
                    'properties' => [
                        'data' => [
                            'type' => 'array',
                            'prefixItems' => [['type' => 'string'], ['type' => 'integer']],
                        ],
                    ],
                ],
            ],
            OpenApiVersion::V3_1,
        );

        $errors = self::groupedErrors(
            $runner,
            ObjectConverter::convert($schema),
            ObjectConverter::convert((object) ['kind' => 'tuple', 'data' => [123, 'oops']]),
        );

        $this->assertNotSame([], $errors, 'tuple ordering must be enforced inside `then`');
    }

    #[Test]
    public function write_only_inside_pattern_properties_actually_rejects_response_leak(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $schema = OpenApiSchemaConverter::convert(
            [
                'type' => 'object',
                'patternProperties' => [
                    '^x-' => [
                        'type' => 'object',
                        'properties' => [
                            'secret' => ['type' => 'string', 'writeOnly' => true],
                            'public' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
            OpenApiVersion::V3_0,
            SchemaContext::Response,
        );

        $errors = self::groupedErrors(
            $runner,
            ObjectConverter::convert($schema),
            ObjectConverter::convert((object) [
                'x-meta' => (object) ['secret' => 'leaked', 'public' => 'ok'],
            ]),
        );

        $this->assertNotSame([], $errors, 'writeOnly leak inside patternProperties must surface in Response');
    }

    #[Test]
    public function prefix_items_inside_pattern_properties_actually_rejects_tuple_violation(): void
    {
        // End-to-end guard for the map-loop body of the new recursion
        // (`patternProperties` values). `prefixItems` is opis-Draft-07-unknown,
        // so an un-lowered tuple silently passes — the regression we are
        // pinning. Cannot reuse `const` here because opis Draft 06+ enforces
        // `const` natively, masking the silent bypass and rendering the test
        // useless as a pre-fix regression guard.
        $runner = new SchemaValidatorRunner(20);
        $schema = OpenApiSchemaConverter::convert(
            [
                'type' => 'object',
                'patternProperties' => [
                    '^x-' => [
                        'type' => 'array',
                        'prefixItems' => [['type' => 'string'], ['type' => 'integer']],
                    ],
                ],
            ],
            OpenApiVersion::V3_1,
        );

        $errors = self::groupedErrors(
            $runner,
            ObjectConverter::convert($schema),
            ObjectConverter::convert((object) ['x-tuple' => [123, 'oops']]),
        );

        $this->assertNotSame([], $errors, 'tuple ordering must be enforced inside patternProperties');
    }

    #[Test]
    public function convert_does_not_mutate_input_schema_with_recursion_into_pattern_properties(): void
    {
        // Mirror `convert_does_not_mutate_input_schema_v31_with_sibling_items`
        // (the #213 immutability pin) for the newly added recursion sites:
        // writing through &$sub references must not leak back into the
        // caller's input array.
        $schema = [
            'type' => 'object',
            'patternProperties' => [
                '^x-' => [
                    'type' => 'object',
                    'properties' => [
                        'secret' => ['type' => 'string', 'writeOnly' => true],
                    ],
                ],
            ],
        ];
        $original = $schema;

        OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);

        $this->assertSame($original, $schema);
    }

    #[Test]
    public function convert_does_not_mutate_input_schema_with_recursion_into_if_then_else(): void
    {
        $schema = [
            'if' => ['type' => 'string', 'nullable' => true],
            'then' => [
                'properties' => [
                    'data' => [
                        'type' => 'array',
                        'prefixItems' => [['type' => 'string']],
                    ],
                ],
            ],
            'else' => [
                'properties' => [
                    'fallback' => ['type' => 'string', 'const' => 'x'],
                ],
            ],
        ];
        $original = $schema;

        OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);

        $this->assertSame($original, $schema);
    }

    #[Test]
    public function convert_does_not_mutate_input_schema_with_multi_entry_pattern_properties(): void
    {
        // The classic `foreach (... as &$sub)` leak only manifests with
        // multiple entries: the by-reference alias survives the loop bound
        // to the last element, and any later write through that name would
        // overwrite that entry. The single-entry pin above passes even if
        // the trailing `unset($sub)` is dropped — this multi-entry version
        // is what genuinely guards the hazard.
        $schema = [
            'type' => 'object',
            'patternProperties' => [
                '^x-' => [
                    'type' => 'object',
                    'properties' => [
                        'secret' => ['type' => 'string', 'writeOnly' => true],
                    ],
                ],
                '^y-' => [
                    'type' => 'object',
                    'properties' => [
                        'another' => ['type' => 'string', 'writeOnly' => true],
                    ],
                ],
            ],
        ];
        $original = $schema;

        OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_0, SchemaContext::Response);

        $this->assertSame($original, $schema);
    }

    #[Test]
    public function convert_does_not_mutate_input_schema_with_multi_entry_dependent_schemas(): void
    {
        $schema = [
            'type' => 'object',
            'dependentSchemas' => [
                'creditCard' => [
                    'properties' => [
                        'currency' => ['type' => 'string', 'const' => 'USD'],
                    ],
                ],
                'wireTransfer' => [
                    'properties' => [
                        'routingNumber' => ['type' => 'string', 'const' => 'US'],
                    ],
                ],
            ],
        ];
        $original = $schema;

        // `dependentSchemas` triggers the #216 warning; this test asserts the
        // input array is not mutated. Assert the exact warning count so an
        // unexpected extra warning fails instead of being silently absorbed.
        $warnings = $this->captureWarnings(static function () use ($schema): void {
            OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
        $this->assertSame($original, $schema);
    }

    #[Test]
    public function boolean_schemas_at_new_recursion_sites_are_preserved(): void
    {
        // Boolean schemas (`true`/`false`) are legal at every subschema
        // position. The `is_array` guards in the recursion block skip them
        // by design — converting a bool would crash. Pin the no-op so a
        // future refactor that drops the guard surfaces here.
        $schema = [
            'if' => true,
            'then' => false,
            'else' => true,
            'contains' => false,
            'propertyNames' => true,
            'patternProperties' => ['^x-' => false],
            'dependentSchemas' => ['k' => true],
        ];

        // The `dependentSchemas` key triggers the #216 warning; this test is
        // about boolean-subschema preservation. Assert the exact warning
        // count so an unexpected extra warning fails instead of being
        // silently absorbed.
        $result = null;
        $warnings = $this->captureWarnings(static function () use ($schema, &$result): void {
            $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
        unset($result['$schema']);
        $this->assertSame($schema, $result);
    }

    #[Test]
    public function dependent_schemas_list_shaped_value_is_skipped(): void
    {
        // `dependentSchemas: { k: ["a", "b"] }` is a spec defect — that
        // list shape belongs under the sibling `dependentRequired`
        // keyword. The converter must not descend into it (descending a
        // list of property-name strings as if it were a schema is the
        // exact silent-routing class the rest of convertInPlace exists to
        // surface). Pin the no-op via shape equality.
        $schema = [
            'dependentSchemas' => [
                'creditCard' => ['billingAddress', 'cvv'],
            ],
        ];

        // The `dependentSchemas` key triggers the #216 warning; this test is
        // about list-shaped-value skipping. Assert the exact warning count so
        // an unexpected extra warning fails instead of being silently
        // absorbed.
        $result = null;
        $warnings = $this->captureWarnings(static function () use ($schema, &$result): void {
            $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1);
        });

        $this->assertSame([], $warnings);
        unset($result['$schema']);
        $this->assertSame($schema, $result);
    }

    #[Test]
    public function unknown_format_inside_pattern_properties_warns(): void
    {
        // warnIfUnknownFormat already dedups by format value across the
        // process; confirming it fires at depth is enough.
        $warnings = $this->captureWarnings(static function (): void {
            OpenApiSchemaConverter::convert(
                [
                    'type' => 'object',
                    'patternProperties' => [
                        '^x-' => ['type' => 'string', 'format' => 'emial'],
                    ],
                ],
                OpenApiVersion::V3_0,
            );
        });

        $this->assertNotSame([], $warnings, 'unknown format inside patternProperties must warn');
        $this->assertTrue(
            str_contains($warnings[0], "format 'emial'"),
            'warning must name the offending format value',
        );
    }

    #[Test]
    public function discriminator_inside_then_is_lowered_when_enforced(): void
    {
        // The converter recurses into `then` (#214), so a discriminator nested
        // there is lowered with the same enforce context — it does not survive
        // into the validator unenforced.
        $root = ['components' => ['schemas' => [
            'A' => ['type' => 'object', 'required' => ['foo']],
        ]]];
        $result = OpenApiSchemaConverter::convert(
            [
                'if' => ['properties' => ['kind' => ['type' => 'string']]],
                'then' => [
                    'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => ['a' => '#/components/schemas/A'],
                    ],
                    'oneOf' => [['type' => 'object']],
                ],
            ],
            OpenApiVersion::V3_0,
            SchemaContext::Response,
            $this->enforcing($root),
        );

        $then = $result['then'];
        $this->assertArrayNotHasKey('discriminator', $then);
        $this->assertArrayHasKey('allOf', $then);
        $this->assertSame(['foo'], $then['allOf'][1]['then']['required']);
    }

    // ========================================
    // Falsy / collection const values
    // ========================================

    #[Test]
    public function v31_const_false_is_preserved(): void
    {
        // `array_key_exists` correctly detects const: false; isset() would not.
        // Pin the implementation choice with an explicit test.
        $result = OpenApiSchemaConverter::convert(['const' => false], OpenApiVersion::V3_1);

        $this->assertFalse($result['const']);
    }

    #[Test]
    public function v31_const_zero_is_preserved(): void
    {
        $result = OpenApiSchemaConverter::convert(['const' => 0], OpenApiVersion::V3_1);

        $this->assertSame(0, $result['const']);
    }

    #[Test]
    public function v31_const_empty_string_is_preserved(): void
    {
        $result = OpenApiSchemaConverter::convert(['const' => ''], OpenApiVersion::V3_1);

        $this->assertSame('', $result['const']);
    }

    #[Test]
    public function v31_const_empty_array_is_preserved(): void
    {
        $result = OpenApiSchemaConverter::convert(['const' => []], OpenApiVersion::V3_1);

        $this->assertSame([], $result['const']);
    }

    // ========================================
    // Empty Schema Object `{}` (#478)
    // ========================================

    #[Test]
    public function empty_schema_object_in_every_subschema_position_becomes_boolean_true(): void
    {
        // `{}` and `[]` are the same PHP value after `json_decode(..., true)`.
        // In a schema position the empty Schema Object is the only legal
        // reading, and boolean `true` is its canonical equivalent — the one
        // form that survives ObjectConverter without an object/array guess.
        $result = OpenApiSchemaConverter::convert(
            [
                'properties' => ['anything' => []],
                'additionalProperties' => [],
                'items' => [],
                'additionalItems' => [],
                'prefixItems' => [[]],
                'allOf' => [[]],
                'anyOf' => [[]],
                'oneOf' => [[]],
                'not' => [],
                'if' => [],
                'then' => [],
                'else' => [],
                'contains' => [],
                'propertyNames' => [],
                'patternProperties' => ['^x-' => []],
                'dependencies' => ['foo' => []],
                'dependentSchemas' => ['foo' => []],
                'unevaluatedProperties' => [],
                'unevaluatedItems' => [],
                'contentSchema' => [],
                '$defs' => ['Anything' => []],
            ],
            OpenApiVersion::V3_1,
        );

        $this->assertTrue($result['properties']['anything']);
        $this->assertTrue($result['additionalProperties']);
        $this->assertTrue($result['items']);
        $this->assertTrue($result['additionalItems']);
        $this->assertTrue($result['prefixItems'][0]);
        $this->assertTrue($result['allOf'][0]);
        $this->assertTrue($result['anyOf'][0]);
        $this->assertTrue($result['oneOf'][0]);
        $this->assertTrue($result['not']);
        $this->assertTrue($result['if']);
        $this->assertTrue($result['then']);
        $this->assertTrue($result['else']);
        $this->assertTrue($result['contains']);
        $this->assertTrue($result['propertyNames']);
        $this->assertTrue($result['patternProperties']['^x-']);
        $this->assertTrue($result['dependencies']['foo']);
        $this->assertTrue($result['dependentSchemas']['foo']);
        $this->assertTrue($result['unevaluatedProperties']);
        $this->assertTrue($result['unevaluatedItems']);
        $this->assertTrue($result['contentSchema']);
        $this->assertTrue($result['$defs']['Anything']);
    }

    #[Test]
    public function empty_schema_object_in_tuple_items_becomes_boolean_true(): void
    {
        // Draft 07 tuple form: only the *elements* are schemas, so an empty
        // element is the one that normalises, not the list itself.
        $result = OpenApiSchemaConverter::convert(
            ['items' => [['type' => 'string'], []]],
            OpenApiVersion::V3_0,
        );

        $this->assertSame(['type' => 'string'], $result['items'][0]);
        $this->assertTrue($result['items'][1]);
    }

    #[Test]
    public function keyword_value_empty_arrays_are_not_treated_as_schemas(): void
    {
        // The cases a naive fix breaks: these positions hold arrays of values
        // or of schemas, never a single schema, so an empty one stays an
        // empty array (opis rejects `enum: []` / `allOf: []` itself — that
        // verdict is opis's to make, and this pins that we do not silently
        // rewrite it into "any value").
        $result = OpenApiSchemaConverter::convert(
            [
                'enum' => [],
                'required' => [],
                'allOf' => [],
                'anyOf' => [],
                'oneOf' => [],
                'prefixItems' => [],
                'dependentRequired' => ['foo' => []],
            ],
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result['enum']);
        $this->assertSame([], $result['required']);
        $this->assertSame([], $result['allOf']);
        $this->assertSame([], $result['anyOf']);
        $this->assertSame([], $result['oneOf']);
        $this->assertSame([], $result['prefixItems']);
        $this->assertSame([], $result['dependentRequired']['foo']);
    }

    #[Test]
    public function non_empty_dependencies_name_list_is_left_alone(): void
    {
        $result = OpenApiSchemaConverter::convert(
            ['dependencies' => ['foo' => ['bar'], 'baz' => ['nullable' => true, 'type' => 'string']]],
            OpenApiVersion::V3_0,
        );

        $this->assertSame(['bar'], $result['dependencies']['foo']);
        $this->assertSame(['string', 'null'], $result['dependencies']['baz']['type']);
    }

    #[Test]
    public function empty_map_valued_keywords_are_dropped(): void
    {
        // Same decode ambiguity, different shape: opis rejects the list form
        // of these keywords outright ("properties must be an object"), and an
        // empty map constrains nothing, so the keyword is removed.
        $result = OpenApiSchemaConverter::convert(
            [
                'type' => 'object',
                'properties' => [],
                'patternProperties' => [],
                'dependencies' => [],
                'dependentSchemas' => [],
                'dependentRequired' => [],
                '$defs' => [],
                'definitions' => [],
            ],
            OpenApiVersion::V3_1,
        );

        $this->assertSame(['type' => 'object', '$schema' => 'https://json-schema.org/draft/2020-12/schema'], $result);
    }

    #[Test]
    public function empty_schema_object_validates_any_value_through_opis(): void
    {
        $runner = new SchemaValidatorRunner(20);
        $schema = OpenApiSchemaConverter::convert(
            [
                'type' => 'object',
                'properties' => ['anything' => []],
                'additionalProperties' => [],
            ],
            OpenApiVersion::V3_0,
        );

        $errors = self::groupedErrors(
            $runner,
            ObjectConverter::convert($schema),
            ObjectConverter::convert((object) ['anything' => 'x', 'whatever' => 1]),
        );

        $this->assertSame([], $errors);
    }

    #[Test]
    public function discriminator_mapping_target_that_is_an_empty_schema_object_lowers_to_any_value(): void
    {
        // The lowering resolves its own subtype schemas, so it has to run them
        // through the same normalisation as every other schema position —
        // `then: []` is not a schema opis accepts.
        $root = ['components' => ['schemas' => [
            'Anything' => [],
            'Cat' => ['type' => 'object', 'required' => ['meow']],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['any' => 'Anything', 'cat' => 'Cat']],
        ];

        $result = OpenApiSchemaConverter::convert(
            $schema,
            OpenApiVersion::V3_1,
            SchemaContext::Response,
            $this->enforcing($root),
        );

        $this->assertTrue($result['allOf'][1]['then']);
        $this->assertSame(['meow'], $result['allOf'][2]['then']['required']);

        $runner = new SchemaValidatorRunner(20);
        $this->assertSame(
            [],
            self::groupedErrors(
                $runner,
                ObjectConverter::convert($result),
                ObjectConverter::convert((object) ['kind' => 'any', 'whatever' => 1]),
            ),
        );
    }

    #[Test]
    public function openapi_32_default_mapping_target_that_is_an_empty_schema_object_lowers_to_any_value(): void
    {
        $root = ['components' => ['schemas' => [
            'Cat' => ['type' => 'object', 'required' => ['meow']],
            'Anything' => [],
        ]]];
        $schema = [
            'type' => 'object',
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['cat' => 'Cat'],
                'defaultMapping' => 'Anything',
            ],
        ];

        $result = OpenApiSchemaConverter::convert(
            $schema,
            OpenApiVersion::V3_2,
            SchemaContext::Response,
            $this->enforcing($root),
        );

        $this->assertTrue($result['allOf'][0]['then']);

        $runner = new SchemaValidatorRunner(20);
        $this->assertSame(
            [],
            self::groupedErrors(
                $runner,
                ObjectConverter::convert($result),
                ObjectConverter::convert((object) ['kind' => 'unmapped']),
            ),
        );
    }

    #[Test]
    public function empty_not_schema_still_rejects_every_instance(): void
    {
        // `not: {}` is the inverse of "any value" — it must reject, not pass.
        $runner = new SchemaValidatorRunner(20);
        $schema = OpenApiSchemaConverter::convert(['not' => []], OpenApiVersion::V3_0);

        $this->assertNotSame([], self::groupedErrors($runner, ObjectConverter::convert($schema), 'anything'));
    }

    #[Test]
    public function a_malformed_list_discriminator_target_stays_a_list(): void
    {
        $root = ['components' => ['schemas' => ['Bad' => [['type' => 'string']]]]];
        $schema = [
            'type' => 'object',
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['bad' => '#/components/schemas/Bad']],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_1, SchemaContext::Response, new DiscriminatorContext($root, true));
        $then = $result['allOf'][1]['then'];

        $this->assertSame([['type' => 'string']], $then);
        $this->expectException(SchemaException::class);
        (new SchemaValidatorRunner(20))->validateStructured(ObjectConverter::convert($result), ObjectConverter::convert(['kind' => 'bad']));
    }

    #[Test]
    public function a_malformed_list_default_mapping_target_stays_a_list(): void
    {
        $root = ['components' => ['schemas' => ['Ok' => ['type' => 'object'], 'Bad' => [['type' => 'string']]]]];
        $schema = [
            'type' => 'object',
            'discriminator' => [
                'propertyName' => 'kind',
                'mapping' => ['ok' => '#/components/schemas/Ok'],
                'defaultMapping' => '#/components/schemas/Bad',
            ],
        ];

        $result = OpenApiSchemaConverter::convert($schema, OpenApiVersion::V3_2, SchemaContext::Response, new DiscriminatorContext($root, true));

        $this->assertSame([['type' => 'string']], $result['allOf'][0]['then']);
    }

    /**
     * Build an enforcing DiscriminatorContext over a stub root spec for the
     * `discriminator.mapping` lowering tests (#262).
     *
     * @param array<string, mixed> $root
     */
    private function enforcing(array $root): DiscriminatorContext
    {
        return new DiscriminatorContext($root, true);
    }

    /**
     * Run the conversion and collect every `E_USER_WARNING` it triggers, in
     * order. Returns the empty list when no warnings fire. Multi-warning
     * tests can inspect the array directly; single-warning tests typically
     * read `$warnings[0] ?? null` and assert on that.
     *
     * Earlier revisions of this helper captured only the first warning and
     * silently absorbed subsequent ones — a code-review audit flagged that
     * shape as a silent-failure factory: a future test schema firing two
     * warnings would lose the second without trace. Collecting everything
     * keeps the visibility surface honest.
     *
     * @return string[]
     */
    private function captureWarnings(callable $fn): array
    {
        $captured = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            if ($errno === E_USER_WARNING) {
                $captured[] = $errstr;

                return true;
            }

            return false;
        });

        try {
            $fn();
        } finally {
            restore_error_handler();
        }

        return $captured;
    }
}
