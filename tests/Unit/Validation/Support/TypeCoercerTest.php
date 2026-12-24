<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Validation\Support\TypeCoercer;

use function hrtime;

class TypeCoercerTest extends TestCase
{
    #[Test]
    public function first_primitive_type_skips_null(): void
    {
        $this->assertSame('integer', TypeCoercer::firstPrimitiveType(['null', 'integer']));
        $this->assertSame('string', TypeCoercer::firstPrimitiveType(['string']));
    }

    #[Test]
    public function first_primitive_type_returns_null_when_only_null_present(): void
    {
        $this->assertNull(TypeCoercer::firstPrimitiveType(['null']));
        $this->assertNull(TypeCoercer::firstPrimitiveType([]));
    }

    #[Test]
    public function coerce_to_int_converts_canonical_digits(): void
    {
        $this->assertSame(0, TypeCoercer::coerceToInt('0'));
        $this->assertSame(42, TypeCoercer::coerceToInt('42'));
        $this->assertSame(-7, TypeCoercer::coerceToInt('-7'));
    }

    #[Test]
    public function coerce_to_int_rejects_non_canonical(): void
    {
        // Leading zero, whitespace, plus sign, decimal — all pass through untouched.
        $this->assertSame('05', TypeCoercer::coerceToInt('05'));
        $this->assertSame('5 ', TypeCoercer::coerceToInt('5 '));
        $this->assertSame('+5', TypeCoercer::coerceToInt('+5'));
        $this->assertSame('3.14', TypeCoercer::coerceToInt('3.14'));
        $this->assertSame('abc', TypeCoercer::coerceToInt('abc'));
    }

    #[Test]
    public function coerce_to_int_falls_back_to_string_on_overflow(): void
    {
        // A canonical-integer shape that exceeds PHP_INT_MAX: the regex passes
        // but `filter_var` returns false, so the original string must survive
        // unchanged so opis can flag the type mismatch instead of quietly
        // receiving a truncated int.
        $overflow = '99999999999999999999';

        $this->assertSame($overflow, TypeCoercer::coerceToInt($overflow));
    }

    #[Test]
    public function coerce_primitive_from_type_handles_boolean_and_number(): void
    {
        $this->assertTrue(TypeCoercer::coercePrimitiveFromType('true', 'boolean'));
        $this->assertFalse(TypeCoercer::coercePrimitiveFromType('FALSE', 'boolean'));
        $this->assertSame(3.14, TypeCoercer::coercePrimitiveFromType('3.14', 'number'));
        $this->assertSame('maybe', TypeCoercer::coercePrimitiveFromType('maybe', 'boolean'));
    }

    #[Test]
    public function coerce_primitive_uses_first_primitive_type_for_multi_type_schema(): void
    {
        $schema = ['type' => ['null', 'integer']];

        $this->assertSame(42, TypeCoercer::coerce('42', $schema));
    }

    #[Test]
    public function coerce_query_handles_array_type(): void
    {
        $schema = ['type' => 'array', 'items' => ['type' => 'integer']];

        $this->assertSame([1, 2, 3], TypeCoercer::coerce(['1', '2', '3'], $schema));
    }

    #[Test]
    public function coerce_query_wraps_scalar_when_type_is_array(): void
    {
        $schema = ['type' => 'array', 'items' => ['type' => 'integer']];

        $this->assertSame([5], TypeCoercer::coerce('5', $schema));
    }

    #[Test]
    public function coerce_query_skips_per_item_coercion_when_items_schema_missing(): void
    {
        // With no `items` schema (or a non-array `items` like an OAS $ref string
        // that slipped past validation), the array is only reindexed — values
        // stay as raw strings so opis surfaces the shape mismatch.
        $schema = ['type' => 'array'];

        $this->assertSame(['1', '2'], TypeCoercer::coerce(['1', '2'], $schema));
    }

    #[Test]
    public function reads_the_type_from_an_allof_branch_when_the_schema_omits_it(): void
    {
        $this->assertSame(5, TypeCoercer::coerce('5', [
            'maximum' => 100,
            'allOf' => [['type' => 'integer']],
        ]));
    }

    #[Test]
    public function reads_query_type_and_items_from_an_allof_branch(): void
    {
        $this->assertSame([1, 2], TypeCoercer::coerce(['1', '2'], [
            'allOf' => [['type' => 'array', 'items' => ['type' => 'integer']]],
        ]));
    }

    /**
     * `allOf` ANDs, so the type the value must end up as is the intersection
     * of every declared type set — not whichever set sits at the top level.
     */
    #[Test]
    public function the_effective_type_is_the_intersection_with_the_allof_branches(): void
    {
        $this->assertSame(5, TypeCoercer::coerce('5', [
            'type' => ['string', 'integer'],
            'allOf' => [['type' => 'integer']],
        ]));

        $this->assertSame([1, 2], TypeCoercer::coerce(['1', '2'], [
            'type' => ['string', 'array'],
            'allOf' => [['type' => 'array', 'items' => ['type' => 'integer']]],
        ]));
    }

    /**
     * `integer` is a subset of `number`, not a sibling of it, so the two
     * narrow to `integer` rather than to nothing.
     */
    #[Test]
    public function integer_and_number_intersect_to_integer(): void
    {
        $this->assertSame(5, TypeCoercer::coerce('5', [
            'type' => 'integer',
            'allOf' => [['type' => 'number']],
        ]));

        $this->assertSame(5, TypeCoercer::coerce('5', [
            'type' => 'number',
            'allOf' => [['type' => 'integer']],
        ]));
    }

    /**
     * Every `items` schema constrains the same elements, so they compose the
     * same way the array's own keywords do.
     */
    #[Test]
    public function item_schemas_compose_across_allof_branches(): void
    {
        $this->assertSame([1, 2], TypeCoercer::coerce(['1', '2'], [
            'type' => 'array',
            'items' => ['type' => ['string', 'integer']],
            'allOf' => [['type' => 'array', 'items' => ['type' => 'integer']]],
        ]));
    }

    /**
     * A union offering both is just `number`; leaving the redundant `integer`
     * in front of it would coerce `3.14` towards an integer and fail.
     */
    #[Test]
    public function a_union_of_integer_and_number_coerces_as_number(): void
    {
        $this->assertSame(3.14, TypeCoercer::coerce('3.14', ['type' => ['integer', 'number']]));

        $this->assertSame(3.14, TypeCoercer::coerce('3.14', [
            'type' => ['integer', 'number'],
            'allOf' => [['type' => 'number']],
        ]));
    }

    #[Test]
    public function contradicting_types_coerce_nothing(): void
    {
        // Nothing satisfies both, so there is no type to coerce towards; the
        // raw value reaches opis, which reports the schema.
        $this->assertSame('5', TypeCoercer::coerce('5', [
            'type' => 'string',
            'allOf' => [['type' => 'integer']],
        ]));
    }

    #[Test]
    public function coerce_object_coerces_each_property_against_its_schema(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['age' => ['type' => 'integer']],
            'allOf' => [['properties' => ['score' => ['type' => 'number']]]],
        ];
        $this->assertSame(
            ['age' => 5, 'score' => 1.5, 'other' => 'true'],
            TypeCoercer::coerce(['age' => '5', 'score' => '1.5', 'other' => 'true'], $schema),
        );

        // `patternProperties` applies alongside `properties`, and
        // `additionalProperties` only to names neither of them covers.
        $this->assertSame(
            ['x-on' => true, 'n' => 5],
            TypeCoercer::coerce(['x-on' => 'true', 'n' => '5'], [
                'type' => 'object',
                'patternProperties' => ['^x-' => ['type' => 'boolean']],
                'additionalProperties' => ['type' => 'integer'],
            ]),
        );

        // An undeclared name follows `additionalProperties`.
        $this->assertSame(
            ['active' => true, 'bad' => 'x'],
            TypeCoercer::coerce(['active' => 'true', 'bad' => 'x'], ['type' => 'object', 'additionalProperties' => ['type' => 'boolean']]),
        );
        $this->assertSame('5', TypeCoercer::coerce('5', $schema));
    }

    #[Test]
    public function a_recursive_member_that_two_keywords_describe_is_coerced_in_linear_time(): void
    {
        $names = [];
        $node = RecursiveSchema::at('', '/components/schemas/Node', true, $names);
        $schema = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer'], 'next' => $node->reference()], 'patternProperties' => ['^next$' => $node->reference()]];
        $node->resolveTo($schema);
        $sent = ['n' => '1'];
        $read = ['n' => 1];
        for ($level = 0; $level < 20; $level++) {
            $sent = ['n' => '1', 'next' => $sent];
            $read = ['n' => 1, 'next' => $read];
        }

        $start = hrtime(true);
        $this->assertSame($read, TypeCoercer::coerce($sent, $schema));
        $this->assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }
}
