<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal\RuleParity;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\RuleParity\ConstraintComparator;
use Studio\Gesso\Internal\RuleParity\FieldConstraints;
use Studio\Gesso\Internal\RuleParity\SchemaFieldLookup;
use Studio\Gesso\OpenApiVersion;

use function array_reverse;

final class ConstraintComparatorTest extends TestCase
{
    #[Test]
    public function max_length_differs(): void
    {
        $result = self::compare(
            new FieldConstraints('name', type: 'string', sizeOf: 'string', max: 255, complete: true),
            ['properties' => ['name' => ['type' => 'string', 'maxLength' => 100]]],
        );

        $this->assertSame(
            [['field' => 'name', 'keyword' => 'max', 'rule' => 'max:255', 'schema' => 'maxLength: 100', 'direction' => 'different']],
            $result['mismatches'],
        );
    }

    #[Test]
    public function presence_is_reported_in_both_directions(): void
    {
        $optional = ['properties' => ['name' => ['type' => 'string']]];
        $required = ['required' => ['name'], 'properties' => ['name' => ['type' => 'string']]];

        $this->assertSame(
            [['keyword' => 'presence', 'direction' => 'rule_stricter']],
            self::keywords(self::compare(new FieldConstraints('name', 'required', type: 'string', complete: true), $optional)),
        );
        $this->assertSame(
            [['keyword' => 'presence', 'direction' => 'spec_stricter']],
            self::keywords(self::compare(new FieldConstraints('name', 'optional', type: 'string', complete: true), $required)),
        );
    }

    /** Laravel's `required` rejects '' and [], which is what a minimum of 1 rejects. */
    #[Test]
    public function a_rule_that_rejects_empty_values_matches_a_minimum_of_one(): void
    {
        $schema = static fn(array $value): array => ['required' => ['f'], 'properties' => ['f' => $value]];
        $rule = static fn(string $type, null|float|int $min = null, bool $rejectsEmpty = true): FieldConstraints => new FieldConstraints('f', 'required', type: $type, sizeOf: $type, min: $min, complete: true, rejectsEmpty: $rejectsEmpty);

        $this->assertSame([], self::compare($rule('string'), $schema(['type' => 'string', 'minLength' => 1]))['mismatches']);
        $this->assertSame([], self::compare($rule('string'), $schema(['type' => 'string']))['mismatches']);
        $this->assertSame([], self::compare($rule('array'), $schema(['type' => 'array', 'minItems' => 1]))['mismatches']);
        $this->assertSame([], self::compare($rule('array'), $schema(['type' => 'object', 'minProperties' => 1]))['mismatches']);

        $minOnly = [['keyword' => 'min', 'direction' => 'spec_stricter']];
        $this->assertSame($minOnly, self::keywords(self::compare($rule('string'), $schema(['type' => 'string', 'minLength' => 2]))));
        $this->assertSame($minOnly, self::keywords(self::compare($rule('string', rejectsEmpty: false), $schema(['type' => 'string', 'minLength' => 1]))));
        $this->assertSame([['keyword' => 'min', 'direction' => 'different']], self::keywords(self::compare($rule('string', 3), $schema(['type' => 'string', 'minLength' => 1]))));
        // `required` accepts 0, so it says nothing about a number's minimum.
        $this->assertSame($minOnly, self::keywords(self::compare(
            new FieldConstraints('f', 'required', type: 'integer', sizeOf: 'numeric', complete: true, rejectsEmpty: true),
            $schema(['type' => 'integer', 'minimum' => 1]),
        )));
    }

    #[Test]
    public function schema_only_enum_needs_a_complete_rule(): void
    {
        $schema = ['properties' => ['status' => ['type' => 'string', 'enum' => ['a', 'b']]]];

        $this->assertSame(
            [['keyword' => 'enum', 'direction' => 'spec_stricter']],
            self::keywords(self::compare(new FieldConstraints('status', type: 'string', complete: true), $schema)),
        );
        $this->assertSame([], self::compare(new FieldConstraints('status', type: 'string'), $schema)['mismatches']);
    }

    #[Test]
    public function enum_sets_compare_as_strings_and_null_goes_to_nullable(): void
    {
        $narrower = self::compare(
            new FieldConstraints('s', type: 'string', enum: ['b', 'a'], complete: true),
            ['properties' => ['s' => ['type' => 'string', 'enum' => ['a', 'b', 'c']]]],
        );
        $this->assertSame(
            [['field' => 's', 'keyword' => 'enum', 'rule' => 'in:a,b', 'schema' => 'enum: [a, b, c]', 'direction' => 'different']],
            $narrower['mismatches'],
        );

        $nullable = self::compare(
            new FieldConstraints('s', nullable: true, type: 'string', enum: ['a', 'b'], complete: true),
            ['properties' => ['s' => ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]]]],
        );
        $this->assertSame([], $nullable['mismatches']);

        $ints = self::compare(
            new FieldConstraints('n', enum: ['1', '2'], complete: true),
            ['properties' => ['n' => ['enum' => [2, 1]]]],
        );
        $this->assertSame([], $ints['mismatches']);
    }

    #[Test]
    public function a_value_set_without_a_type_rule_already_fixes_the_type(): void
    {
        $this->assertSame([], self::compare(
            new FieldConstraints('s', enum: ['a', 'b'], complete: true),
            ['properties' => ['s' => ['type' => 'string', 'enum' => ['a', 'b']]]],
        )['mismatches']);
    }

    #[Test]
    public function strict_scalar_types_compare_with_the_schema_type(): void
    {
        $schema = static fn(string $type): array => ['properties' => ['n' => ['type' => $type]]];

        $this->assertSame([], self::compare(new FieldConstraints('n', type: 'integer', complete: true), $schema('integer'))['mismatches']);
        $this->assertSame([], self::compare(new FieldConstraints('n', type: 'number', complete: true), $schema('integer'))['mismatches']);
        $this->assertSame(
            [['keyword' => 'type', 'direction' => 'different']],
            self::keywords(self::compare(new FieldConstraints('n', type: 'integer', complete: true), $schema('string'))),
        );
        // Accepts both, so there is nothing to compare.
        $this->assertSame([], self::compare(new FieldConstraints('n', type: 'scalar', complete: true), $schema('string'))['mismatches']);
    }

    #[Test]
    public function numeric_bounds_and_exclusive_minimum(): void
    {
        $rule = new FieldConstraints('n', sizeOf: 'numeric', min: 1, complete: true);

        $this->assertSame([], self::compare($rule, ['properties' => ['n' => ['minimum' => 1]]])['mismatches']);
        $this->assertSame(
            [['field' => 'n', 'keyword' => 'min', 'rule' => 'min:1', 'schema' => 'exclusiveMinimum: 1', 'direction' => 'different']],
            self::compare($rule, ['properties' => ['n' => ['exclusiveMinimum' => 1]]])['mismatches'],
        );
        $this->assertSame(
            [['field' => 'n', 'keyword' => 'min', 'rule' => 'min:1', 'schema' => 'exclusiveMinimum: 1', 'direction' => 'different']],
            self::compare($rule, ['properties' => ['n' => ['minimum' => 1, 'exclusiveMinimum' => true]]], OpenApiVersion::V3_0)['mismatches'],
        );
    }

    #[Test]
    public function size_without_a_type_rule_follows_the_schema_or_is_unanalysed(): void
    {
        $min = new FieldConstraints('x', min: 3);

        $this->assertSame(
            [['field' => 'x', 'reason' => 'size_without_numeric_rule']],
            self::compare($min, ['properties' => ['x' => ['type' => 'integer', 'minimum' => 3]]])['unanalysed'],
        );
        $this->assertSame(
            [['field' => 'x', 'reason' => 'size_without_type']],
            self::compare($min, ['properties' => ['x' => []]])['unanalysed'],
        );
        $this->assertSame([], self::compare($min, ['properties' => ['x' => ['type' => 'string', 'minLength' => 3]]])['mismatches']);
        $this->assertSame(
            ['field' => 'x', 'keyword' => 'min', 'rule' => 'min:3', 'schema' => 'minProperties: 2', 'direction' => 'different'],
            self::compare(
                new FieldConstraints('x', type: 'array', sizeOf: 'array', min: 3),
                ['properties' => ['x' => ['type' => 'object', 'minProperties' => 2]]],
            )['mismatches'][0],
        );
    }

    #[Test]
    public function nullable_by_version_and_only_in_the_body(): void
    {
        $rejects = new FieldConstraints('s', nullable: false, type: 'string', complete: true);
        $v30 = ['properties' => ['s' => ['type' => 'string', 'nullable' => true]]];
        $v31 = ['properties' => ['s' => ['type' => ['string', 'null']]]];

        $this->assertSame([['keyword' => 'nullable', 'direction' => 'rule_stricter']], self::keywords(self::compare($rejects, $v30, OpenApiVersion::V3_0)));
        $this->assertSame([['keyword' => 'nullable', 'direction' => 'rule_stricter']], self::keywords(self::compare($rejects, $v31)));
        // 3.1 ignores `nullable`.
        $this->assertSame([], self::compare($rejects, $v30)['mismatches']);
        $this->assertSame([], self::compare($rejects, $v31, location: 'query')['mismatches']);
        $this->assertSame(
            [['keyword' => 'nullable', 'direction' => 'spec_stricter']],
            self::keywords(self::compare(new FieldConstraints('s', nullable: true, type: 'string', complete: true), ['properties' => ['s' => ['type' => 'string']]])),
        );
    }

    #[Test]
    public function type_rules_against_schema_types(): void
    {
        $object = ['properties' => ['x' => ['type' => 'object']]];

        $this->assertSame([], self::compare(new FieldConstraints('x', type: 'array', complete: true), $object)['mismatches']);
        $this->assertSame(
            [['field' => 'x', 'keyword' => 'type', 'rule' => 'list', 'schema' => 'type: object', 'direction' => 'different']],
            self::compare(new FieldConstraints('x', type: 'list', complete: true), $object)['mismatches'],
        );
    }

    #[Test]
    public function undeclared_field_and_lookup_stop(): void
    {
        $this->assertSame(
            [['field' => 'ghost', 'keyword' => 'field', 'rule' => 'ghost', 'schema' => null, 'direction' => 'different']],
            self::compare(new FieldConstraints('ghost', 'required'), ['properties' => ['name' => ['type' => 'string']]])['mismatches'],
        );
        $this->assertSame(
            ['mismatches' => [], 'unanalysed' => [['field' => 'a.b', 'reason' => 'schema_disjunction']]],
            self::compare(new FieldConstraints('a.b', 'required'), ['properties' => ['a' => ['anyOf' => [['type' => 'object'], ['type' => 'array']]]]]),
        );
    }

    #[Test]
    public function all_of_branches_are_conjoined_in_any_order(): void
    {
        $rule = new FieldConstraints('s', type: 'string', sizeOf: 'string', max: 10, complete: true);
        $branches = [['type' => 'string', 'maxLength' => 5], ['maxLength' => 10]];
        $expected = [['field' => 's', 'keyword' => 'max', 'rule' => 'max:10', 'schema' => 'maxLength: 5', 'direction' => 'different']];

        $this->assertSame($expected, self::compare($rule, ['properties' => ['s' => ['allOf' => $branches]]])['mismatches']);
        $this->assertSame($expected, self::compare($rule, ['properties' => ['s' => ['allOf' => array_reverse($branches)]]])['mismatches']);
        // The same property declared by two branches is conjoined too.
        $this->assertSame($expected, self::compare($rule, ['allOf' => [
            ['properties' => ['s' => $branches[0]]],
            ['properties' => ['s' => $branches[1]]],
        ]])['mismatches']);

        $this->assertSame([], self::compare(
            new FieldConstraints('e', type: 'string', enum: ['b', 'c'], complete: true),
            ['properties' => ['e' => ['type' => 'string', 'allOf' => [['enum' => ['a', 'b', 'c']], ['enum' => ['b', 'c', 'd']]]]]],
        )['mismatches']);
        $this->assertSame(
            ['mismatches' => [], 'unanalysed' => [['field' => 'e', 'reason' => 'not_compared']]],
            self::compare(new FieldConstraints('e', enum: ['a']), ['properties' => ['e' => ['allOf' => [['enum' => ['a']], ['enum' => ['b']]]]]]),
        );
    }

    #[Test]
    public function nullable_needs_null_to_pass_every_constraint(): void
    {
        $rejects = new FieldConstraints('s', nullable: false, type: 'string', enum: ['a'], complete: true);
        $this->assertSame([], self::compare($rejects, ['properties' => ['s' => ['type' => ['string', 'null'], 'enum' => ['a']]]])['mismatches']);

        $accepts = new FieldConstraints('s', nullable: true, type: 'string', complete: true);
        $this->assertSame(
            [['keyword' => 'nullable', 'direction' => 'spec_stricter']],
            self::keywords(self::compare($accepts, ['properties' => ['s' => ['anyOf' => [['type' => 'string']]]]])),
        );
    }

    #[Test]
    public function inclusive_and_exclusive_bounds_resolve_to_the_tighter_one(): void
    {
        $this->assertSame([], self::compare(
            new FieldConstraints('n', sizeOf: 'numeric', min: 10, complete: true),
            ['properties' => ['n' => ['minimum' => 10, 'exclusiveMinimum' => 0]]],
        )['mismatches']);
        $this->assertSame(
            [['field' => 'n', 'keyword' => 'max', 'rule' => 'max:5', 'schema' => 'exclusiveMaximum: 5', 'direction' => 'different']],
            self::compare(
                new FieldConstraints('n', sizeOf: 'numeric', max: 5, complete: true),
                ['properties' => ['n' => ['maximum' => 5, 'exclusiveMaximum' => 5]]],
            )['mismatches'],
        );
    }

    #[Test]
    public function enum_sets_sort_as_strings(): void
    {
        $this->assertSame([], self::compare(
            new FieldConstraints('n', enum: ['1', '01'], complete: true),
            ['properties' => ['n' => ['enum' => ['01', '1']]]],
        )['mismatches']);
    }

    /**
     * @param array<string, mixed> $root
     * @param 'body'|'query' $location
     *
     * @return array{mismatches: list<array{field: string, keyword: string, rule: ?string, schema: ?string, direction: string}>, unanalysed: list<array{field: string, reason: string}>}
     */
    private static function compare(FieldConstraints $rule, array $root, OpenApiVersion $version = OpenApiVersion::V3_1, string $location = 'body'): array
    {
        return ConstraintComparator::compare($rule, SchemaFieldLookup::find(['type' => 'object', ...$root], $rule->path), $location, $version);
    }

    /**
     * @param array{mismatches: list<array{field: string, keyword: string, rule: ?string, schema: ?string, direction: string}>, unanalysed: list<array{field: string, reason: string}>} $result
     *
     * @return list<array{keyword: string, direction: string}>
     */
    private static function keywords(array $result): array
    {
        $out = [];
        foreach ($result['mismatches'] as $m) {
            $out[] = ['keyword' => $m['keyword'], 'direction' => $m['direction']];
        }

        return $out;
    }
}
