<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal\RuleParity;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\RuleParity\SchemaFieldLookup;

final class SchemaFieldLookupTest extends TestCase
{
    #[Test]
    public function wildcard_descends_into_items(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => [
            'type' => 'array',
            'items' => ['type' => 'object', 'required' => ['b'], 'properties' => ['b' => ['type' => 'string', 'maxLength' => 3]]],
        ]]];

        $this->assertSame(
            ['schema' => ['type' => 'string', 'maxLength' => 3], 'required' => true, 'stop' => null],
            SchemaFieldLookup::find($schema, 'a.*.b'),
        );
        $this->assertNull(SchemaFieldLookup::find($schema, 'a.*')['required']);
    }

    #[Test]
    public function wildcard_on_a_map_uses_additional_properties_and_stops_on_an_open_one(): void
    {
        $typed = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];
        $this->assertSame(['type' => 'integer'], SchemaFieldLookup::find($typed, '*')['schema']);

        foreach ([['type' => 'object'], ['type' => 'object', 'additionalProperties' => true]] as $open) {
            $this->assertSame('not_compared', SchemaFieldLookup::find($open, '*')['stop']);
            $this->assertSame('not_compared', SchemaFieldLookup::find($open, 'x')['stop']);
        }
    }

    #[Test]
    public function disjunction_on_the_way_or_at_the_leaf_stops(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'a' => ['oneOf' => [['type' => 'object', 'properties' => ['b' => []]], ['type' => 'string']]],
        ]];

        $this->assertSame('schema_disjunction', SchemaFieldLookup::find($schema, 'a.b')['stop']);
        $this->assertSame('schema_disjunction', SchemaFieldLookup::find($schema, 'a')['stop']);
    }

    #[Test]
    public function nullable_union_is_walked_and_the_leaf_keeps_its_null_branch(): void
    {
        $leaf = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];
        $schema = ['type' => 'object', 'properties' => [
            'a' => ['anyOf' => [['type' => 'object', 'properties' => ['b' => $leaf]], ['type' => 'null']]],
        ]];

        $this->assertSame(['schema' => $leaf, 'required' => false, 'stop' => null], SchemaFieldLookup::find($schema, 'a.b'));
    }

    #[Test]
    public function all_of_merges_properties_and_required(): void
    {
        $schema = ['allOf' => [
            ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'string']]],
            ['properties' => ['b' => ['type' => 'integer']]],
        ]];

        $this->assertTrue(SchemaFieldLookup::find($schema, 'a')['required']);
        $this->assertSame(['schema' => ['type' => 'integer'], 'required' => false, 'stop' => null], SchemaFieldLookup::find($schema, 'b'));
    }

    #[Test]
    public function undeclared_field_has_no_schema_and_escaped_dot_is_a_literal_key(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a.b' => ['type' => 'string'], 'a' => ['type' => 'string']]];

        $this->assertSame(['type' => 'string'], SchemaFieldLookup::find($schema, 'a\.b')['schema']);
        $this->assertSame(['schema' => null, 'required' => null, 'stop' => null], SchemaFieldLookup::find($schema, 'missing'));
        $this->assertSame(['schema' => null, 'required' => null, 'stop' => null], SchemaFieldLookup::find($schema, 'a.b'));
    }

    #[Test]
    public function disjunction_inside_all_of_stops_on_the_way_and_at_the_leaf(): void
    {
        $union = ['anyOf' => [['type' => 'string'], ['type' => 'integer']]];
        $schema = ['type' => 'object', 'properties' => [
            'leaf' => ['allOf' => [$union]],
            'mid' => ['allOf' => [['oneOf' => [['type' => 'object', 'properties' => ['b' => []]], ['type' => 'string']]]]],
        ]];

        $this->assertSame('schema_disjunction', SchemaFieldLookup::find($schema, 'leaf')['stop']);
        $this->assertSame('schema_disjunction', SchemaFieldLookup::find($schema, 'mid.b')['stop']);
    }

    #[Test]
    public function boolean_property_schemas_are_declared_but_not_compared(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'any' => true,
            'never' => false,
            'typed' => ['type' => 'string'],
        ], 'allOf' => [['properties' => ['typed' => false]]]];

        $this->assertSame(['schema' => null, 'required' => null, 'stop' => 'not_compared'], SchemaFieldLookup::find($schema, 'any'));
        $this->assertSame(['schema' => null, 'required' => null, 'stop' => 'not_compared'], SchemaFieldLookup::find($schema, 'never'));
        $this->assertSame(['schema' => null, 'required' => null, 'stop' => 'not_compared'], SchemaFieldLookup::find($schema, 'typed'));
    }

    #[Test]
    public function additional_properties_resolve_through_all_of_and_nullable_unions(): void
    {
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'string']];

        $this->assertSame(['type' => 'string'], SchemaFieldLookup::find(['allOf' => [$map]], '*')['schema']);
        $this->assertSame(['type' => 'string'], SchemaFieldLookup::find(['anyOf' => [$map, ['type' => 'null']]], '*')['schema']);
        $this->assertSame(['type' => 'string'], SchemaFieldLookup::find(['allOf' => [$map]], 'key')['schema']);
    }
}
