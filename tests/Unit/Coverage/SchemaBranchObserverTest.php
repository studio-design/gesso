<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Coverage\SchemaBranchObserver;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Support\ObjectConverter;
use TypeError;

use function array_fill;
use function array_filter;
use function array_keys;
use function array_slice;
use function in_array;
use function is_int;
use function is_string;
use function json_encode;

final class SchemaBranchObserverTest extends TestCase
{
    private const NULLABLE_31 = ['type' => ['string', 'null']];

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideLocations_under_keywords_that_can_rule_out_a_side_are_skippedCases(): iterable
    {
        foreach (['allOf', 'anyOf', 'oneOf', 'not', 'if', 'discriminator', 'patternProperties', '$ref', '$dynamicRef', '$recursiveRef'] as $keyword) {
            yield "ancestor with {$keyword}" => [['type' => 'object', $keyword => [], 'properties' => ['a' => self::NULLABLE_31]]];
        }
        yield 'enum on the node' => [['type' => 'object', 'properties' => ['a' => self::NULLABLE_31 + ['enum' => ['x', null]]]]];
        yield 'const null on the node' => [['type' => 'object', 'properties' => ['a' => self::NULLABLE_31 + ['const' => null]]]];
        yield 'only null in the type list' => [['type' => 'object', 'properties' => ['a' => ['type' => ['null']]]]];
        foreach (['contains', 'minContains', 'maxContains'] as $keyword) {
            yield "items next to {$keyword}" => [['type' => 'array', $keyword => $keyword === 'contains' ? ['type' => 'null'] : 1, 'items' => self::NULLABLE_31]];
        }
        yield 'tuple items' => [['type' => 'array', 'items' => [self::NULLABLE_31]]];
        yield 'items next to prefixItems' => [['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => self::NULLABLE_31]];
    }

    /** @return iterable<string, array{mixed}> */
    public static function provideAn_insertion_is_tried_unless_the_object_is_exactly_at_a_valid_boundCases(): iterable
    {
        yield 'room left' => [3];
        // an accepted body above the bound: the keyword did not apply
        yield 'already above' => [1];
        foreach ([2.5, '2', -1, true, ['$data' => '/n'], 1.0e30] as $bound) {
            yield json_encode($bound, JSON_THROW_ON_ERROR) => [$bound];
        }
    }

    #[Test]
    public function oas_30_records_nullable_true_next_to_a_type(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'nullable' => true]]];

        $this->assertSame(
            ['/properties/a/nullable' => ['kind' => 'nullable', 'outcomes' => ['non_null' => false, 'null' => true]]],
            self::nullableRows(['a' => null], $schema, OpenApiVersion::V3_0),
        );
    }

    #[Test]
    public function oas_31_records_a_type_list_with_null_and_ignores_the_30_keyword(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'a' => self::NULLABLE_31,
            'b' => ['type' => 'string', 'nullable' => true],
        ]];

        $this->assertSame(
            ['/properties/a/type' => ['kind' => 'nullable', 'outcomes' => ['non_null' => true, 'null' => false]]],
            self::nullableRows(['a' => 'x', 'b' => 'y'], $schema, OpenApiVersion::V3_1),
        );
    }

    #[Test]
    public function an_absent_property_is_not_observed(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => self::NULLABLE_31]];

        $this->assertSame([], self::nullableRows(['b' => 1], $schema, OpenApiVersion::V3_1));
    }

    #[Test]
    public function list_items_share_one_pointer_and_property_names_are_escaped(): void
    {
        $schema = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a/b~c' => self::NULLABLE_31]]];

        $this->assertSame(
            ['/items/properties/a~1b~0c/type' => ['kind' => 'nullable', 'outcomes' => ['non_null' => true, 'null' => true]]],
            self::nullableRows([['a/b~c' => 'x'], ['a/b~c' => null]], $schema, OpenApiVersion::V3_1),
        );
    }

    /** @param array<string, mixed> $schema */
    #[Test]
    #[DataProvider('provideLocations_under_keywords_that_can_rule_out_a_side_are_skippedCases')]
    public function locations_under_keywords_that_can_rule_out_a_side_are_skipped(array $schema): void
    {
        $body = ($schema['type'] ?? null) === 'array' ? ['x', null] : ['a' => null];

        $this->assertSame([], self::nullableRows($body, $schema, OpenApiVersion::V3_1));
    }

    #[Test]
    public function oas_30_nullable_without_a_type_is_skipped(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['nullable' => true]]];

        $this->assertSame([], self::nullableRows(['a' => null], $schema, OpenApiVersion::V3_0));
    }

    #[Test]
    public function a_null_root_against_a_nullable_root_is_observed(): void
    {
        $this->assertSame(
            ['/type' => ['kind' => 'nullable', 'outcomes' => ['non_null' => false, 'null' => true]]],
            self::nullableRows(null, ['type' => ['object', 'null']], OpenApiVersion::V3_2),
        );
    }

    #[Test]
    public function without_a_validator_property_and_array_rows_hold_only_what_the_body_showed(): void
    {
        $schema = ['type' => 'object', 'required' => ['id', 'least'], 'properties' => [
            'id' => ['type' => 'integer'],
            'nick' => ['type' => 'string'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            'least' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string']],
            'tuple' => ['type' => 'array', 'items' => [['type' => 'string']]],
        ]];

        $this->assertSame([
            '/properties/nick' => ['kind' => 'property', 'outcomes' => ['absent' => true]],
            '/properties/tags' => ['kind' => 'property', 'outcomes' => ['present' => true]],
            '/properties/tags/items' => ['kind' => 'array', 'outcomes' => ['empty' => true]],
            '/properties/tuple' => ['kind' => 'property', 'outcomes' => ['present' => true]],
        ], SchemaBranchObserver::observe(ObjectConverter::convert(['id' => 1, 'tags' => [], 'least' => ['a'], 'tuple' => ['a']]), $schema, OpenApiVersion::V3_1));
    }

    #[Test]
    public function only_the_first_instance_is_tried_and_known_outcomes_are_not_proven_again(): void
    {
        $schema = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']]]];
        $body = ObjectConverter::convert([['a' => 'x', 'b' => 'y'], ['a' => 'z', 'b' => 'w']]);
        $tried = [];
        $accepts = static function (mixed $copy) use (&$tried): bool {
            $tried[] = json_encode($copy, JSON_THROW_ON_ERROR);

            return true;
        };

        $rows = SchemaBranchObserver::observe($body, $schema, OpenApiVersion::V3_1, $accepts, [
            '/items/properties/b' => ['kind' => 'property', 'outcomes' => ['absent' => true]],
        ]);

        $this->assertSame(['[]', '[{"b":"y"},{"a":"z","b":"w"}]'], $tried);
        $this->assertSame([
            '/items' => ['kind' => 'array', 'outcomes' => ['non_empty' => true, 'empty' => false]],
            '/items/properties/a' => ['kind' => 'property', 'outcomes' => ['present' => true, 'absent' => false]],
            '/items/properties/b' => ['kind' => 'property', 'outcomes' => ['present' => true]],
        ], $rows);
    }

    #[Test]
    public function every_candidate_gets_its_own_copy_and_the_observed_body_is_untouched(): void
    {
        $schema = ['type' => 'object', 'properties' => ['p' => ['type' => 'integer', 'example' => 7]]];
        $body = ObjectConverter::convert(['q' => 1]);
        $tried = [];
        $accepts = static function (mixed $copy) use (&$tried): bool {
            $tried[] = json_encode($copy, JSON_THROW_ON_ERROR);
            // as opis does with `default`, and as a throwing keyword would
            $copy->filled = true;

            throw new TypeError('rejected');
        };

        $rows = SchemaBranchObserver::observe($body, $schema, OpenApiVersion::V3_1, $accepts);

        $this->assertSame(['{"q":1,"p":7}', '{"q":1,"p":0}'], $tried);
        $this->assertSame(['/properties/p' => ['kind' => 'property', 'outcomes' => ['absent' => true]]], $rows);
        $this->assertSame('{"q":1}', json_encode($body, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function an_insertion_into_an_object_at_its_max_properties_is_not_tried(): void
    {
        $child = ['type' => 'string'];
        foreach ([2, 2.0] as $bound) {
            $schema = ['type' => 'object', 'maxProperties' => $bound, 'required' => ['id'], 'properties' => ['id' => $child, 'a' => $child, 'b' => $child]];
            $absent = ['kind' => 'property', 'outcomes' => ['absent' => true]];
            $judged = ['kind' => 'property', 'outcomes' => ['absent' => true, 'present' => false]];

            $full = ObjectConverter::convert(['id' => 'x', 'tag' => 'y']);
            $this->assertSame([['/properties/a' => $absent, '/properties/b' => $absent], []], self::tried($full, $schema));
            $this->assertSame('{"id":"x","tag":"y"}', json_encode($full, JSON_THROW_ON_ERROR));

            // the same locations in a smaller object still have their chance
            $this->assertSame(
                [['/properties/a' => $judged, '/properties/b' => $judged], ['{"id":"x","a":""}', '{"id":"x","b":""}']],
                self::tried(ObjectConverter::convert(['id' => 'x']), $schema),
            );
        }

        $this->assertSame([], self::tried(new stdClass(), ['type' => 'object', 'maxProperties' => 0, 'properties' => ['a' => $child]])[1]);
    }

    #[Test]
    #[DataProvider('provideAn_insertion_is_tried_unless_the_object_is_exactly_at_a_valid_boundCases')]
    public function an_insertion_is_tried_unless_the_object_is_exactly_at_a_valid_bound(mixed $bound): void
    {
        $schema = ['type' => 'object', 'maxProperties' => $bound, 'properties' => ['a' => ['type' => 'string']]];

        $this->assertSame(['{"x":1,"y":2,"a":""}'], self::tried(ObjectConverter::convert(['x' => 1, 'y' => 2]), $schema)[1]);
    }

    #[Test]
    public function only_insertions_into_the_full_object_itself_are_skipped(): void
    {
        $child = ['type' => 'string'];
        $full = ['type' => 'object', 'maxProperties' => 2, 'properties' => ['p' => $child, 'tags' => ['type' => 'array', 'items' => $child], 'r' => $child]];
        $this->assertSame(
            ['{"tags":["a"]}', '{"p":"x"}', '{"p":"x","tags":[]}'],
            self::tried(ObjectConverter::convert(['p' => 'x', 'tags' => ['a']]), $full)[1],
            'removals and array edits leave the count alone or lower it',
        );

        $nested = static fn(int $outer, int $inner): array => ['type' => 'object', 'maxProperties' => $outer, 'required' => ['in'], 'properties' => [
            'in' => ['type' => 'object', 'maxProperties' => $inner, 'properties' => ['a' => $child]],
            'b' => $child,
        ]];
        $body = ObjectConverter::convert(['in' => ['x' => 1]]);
        $this->assertSame(['{"in":{"x":1,"a":""}}'], self::tried($body, $nested(1, 2))[1]);
        $this->assertSame(['{"in":{"x":1},"b":""}'], self::tried($body, $nested(2, 1))[1]);

        // the first instance is full; a later one is retried only when it has room
        $list = ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'maxProperties' => 2, 'required' => ['p', 'q'], 'properties' => ['p' => $child, 'q' => $child, 'r' => $child]]];
        $this->assertSame(
            [['/items/properties/r' => ['kind' => 'property', 'outcomes' => ['absent' => true, 'present' => false]]], ['[{"p":"x","q":"y"},{"p":"x","r":""}]']],
            self::tried(ObjectConverter::convert([['p' => 'x', 'q' => 'y'], ['p' => 'x']]), $list),
        );
        $this->assertSame([], self::tried(ObjectConverter::convert([['p' => 'x', 'q' => 'y'], ['p' => 'x', 'x' => 1]]), $list)[1]);
    }

    #[Test]
    public function a_property_is_retried_on_the_first_of_three_later_instances_with_other_keys(): void
    {
        $schema = ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'properties' => [
            'a' => ['type' => 'string'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]]];
        $tried = static function (array $items) use ($schema): array {
            $copies = [];
            SchemaBranchObserver::observe(ObjectConverter::convert($items), $schema, OpenApiVersion::V3_1, static function (mixed $copy) use (&$copies): bool {
                $copies[] = json_encode($copy, JSON_THROW_ON_ERROR);

                return false;
            });

            return $copies;
        };
        $same = ['tags' => []];

        $this->assertSame(
            [
                '[{"tags":[],"a":""},{"tags":[],"x":1},{"tags":[],"y":1}]',
                '[{},{"tags":[],"x":1},{"tags":[],"y":1}]',
                '[{"tags":[""]},{"tags":[],"x":1},{"tags":[],"y":1}]',
                '[{"tags":[]},{"tags":[],"x":1,"a":""},{"tags":[],"y":1}]',
                '[{"tags":[]},{"x":1},{"tags":[],"y":1}]',
            ],
            $tried([$same, $same + ['x' => 1], $same + ['y' => 1]]),
            'one retry per property, on the first instance with other keys, and none for the array',
        );
        $this->assertCount(3, $tried([$same, $same, $same, $same, $same + ['x' => 1]]), 'only three later instances are kept');
        $this->assertCount(3, $tried(array_fill(0, 100, $same)), 'items of one shape are not retried');
        $this->assertCount(3, $tried([$same + ['x' => 1], ['x' => 1] + $same]), 'key order does not make another shape');
    }

    #[Test]
    public function retries_are_charged_to_the_structure_budget_before_known_rows(): void
    {
        $properties = [];
        for ($i = 0; $i < 50; $i++) {
            $properties["p{$i}"] = ['type' => 'string'];
        }
        $schema = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $properties]];
        $body = [new stdClass(), ObjectConverter::convert(['x' => 1])];
        $calls = 0;
        $accepts = static function () use (&$calls): bool {
            $calls++;

            return false;
        };

        // the array, 50 first instances, then 49 of the 50 retries
        SchemaBranchObserver::observe($body, $schema, OpenApiVersion::V3_1, $accepts);
        $this->assertSame(SchemaBranchObserver::STRUCTURE_PROOF_BUDGET, $calls);

        $known = [];
        for ($i = 0; $i < 49; $i++) {
            $known["/items/properties/p{$i}"] = ['kind' => 'property', 'outcomes' => ['absent' => true, 'present' => false]];
        }
        $calls = 0;
        SchemaBranchObserver::observe($body, $schema, OpenApiVersion::V3_1, $accepts, $known);
        $this->assertSame(2, $calls, 'the array and the first instance of p49; its retry no longer fits');
    }

    #[Test]
    public function a_zero_value_a_keyword_could_reject_is_not_tried(): void
    {
        $calls = 0;
        $accepts = static function () use (&$calls): bool {
            $calls++;

            return true;
        };
        $outcomes = static fn(array|bool $child): array => SchemaBranchObserver::observe(
            new stdClass(),
            ['type' => 'object', 'properties' => ['p' => $child]],
            OpenApiVersion::V3_1,
            $accepts,
        )['/properties/p']['outcomes'];

        foreach ([
            ['type' => 'string', 'format' => 'date-time', 'maxLength' => 10],
            ['type' => 'string', 'format' => 'email', 'pattern' => '^x'],
            ['type' => 'object', 'required' => ['id']],
            ['type' => 'string', 'writeOnly' => true],
            false,
        ] as $child) {
            $this->assertSame(['absent' => true], $outcomes($child));
        }
        $this->assertSame(0, $calls, 'nothing was validated');

        foreach ([
            [], true, ['type' => 'string', 'maxLength' => 3, 'x-note' => 1],
            ['type' => 'string', 'format' => 'date-time', 'example' => '2026-01-01T00:00:00Z'],
            ['type' => 'string', 'format' => 'date-time', 'maxLength' => 20.0],
        ] as $child) {
            $this->assertSame(['absent' => true, 'present' => false], $outcomes($child));
        }
        $this->assertSame(5, $calls);
    }

    #[Test]
    public function a_format_the_empty_string_fails_is_tried_with_its_sample_value(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'at' => ['type' => ['null', 'string'], 'format' => 'date-time'],
            'id' => ['type' => 'integer', 'format' => 'int64'],
            'ref' => ['type' => 'string', 'format' => 'uri-reference'],
            'odd' => ['type' => 'string', 'format' => 'x-custom'],
        ]];

        $this->assertSame(
            ['{"at":"1970-01-01T00:00:00Z"}', '{"id":0}', '{"ref":""}', '{"odd":""}'],
            self::tried(new stdClass(), $schema)[1],
        );
    }

    #[Test]
    public function array_and_property_proofs_stop_at_the_structure_budget_charged_before_known_rows(): void
    {
        $properties = [];
        for ($i = 0; $i < 99; $i++) {
            $properties["p{$i}"] = ['type' => 'string'];
        }
        // two candidates do not fit in the one validation left; the next location still does
        $properties['two'] = ['type' => 'integer', 'example' => 5];
        $properties['last'] = ['type' => 'string'];
        $properties['past'] = ['type' => 'string'];
        $schema = ['type' => 'object', 'properties' => $properties];
        $tried = [];
        $accepts = static function (mixed $copy) use (&$tried): bool {
            $tried[] = array_keys((array) $copy);

            return false;
        };

        SchemaBranchObserver::observe(new stdClass(), $schema, OpenApiVersion::V3_1, $accepts);
        $this->assertCount(SchemaBranchObserver::STRUCTURE_PROOF_BUDGET, $tried);
        $this->assertSame([['last']], array_slice($tried, -1));

        // known locations are charged too, so a later body tries no other location
        $known = [];
        foreach (array_keys($properties) as $name) {
            $known['/properties/' . $name] = ['kind' => 'property', 'outcomes' => ['absent' => true, 'present' => false]];
        }
        unset($known['/properties/past']);
        $tried = [];
        SchemaBranchObserver::observe(new stdClass(), $schema, OpenApiVersion::V3_1, $accepts, $known);
        $this->assertSame([], $tried);
    }

    #[Test]
    public function every_union_candidate_is_charged_to_the_proof_budget(): void
    {
        // each integer branch has two candidates: its `example`, which the body rejects, then `0`
        $properties = [];
        $body = new stdClass();
        for ($i = 0; $i < 32; $i++) {
            $properties["p{$i}"] = ['oneOf' => [['type' => 'string'], ['type' => 'integer', 'example' => 5]]];
            $body->{"p{$i}"} = 'a';
        }
        $validations = 0;
        $rows = SchemaBranchObserver::observe(
            $body,
            ['type' => 'object', 'required' => array_keys($properties), 'properties' => $properties],
            OpenApiVersion::V3_1,
            static function (mixed $copy) use (&$validations): bool {
                $validations++;

                return !in_array(5, (array) $copy, true);
            },
            acceptsBranch: static fn(string $key, array $branch, mixed $value): bool => $branch['type'] === 'string' ? is_string($value) : is_int($value),
        );

        $this->assertSame(SchemaBranchObserver::PROOF_BUDGET, $validations);
        $this->assertSame(['0' => true, '1' => false], $rows['/properties/p15/oneOf']['outcomes']);
        $this->assertSame(['kind' => 'oneOf', 'outcomes' => ['0' => true], 'incomplete' => true], $rows['/properties/p16/oneOf']);
    }

    /**
     * The rows and every changed copy the observer asked to validate, all accepted.
     *
     * @param array<string, mixed> $schema
     *
     * @return array{array<string, mixed>, list<string>}
     */
    private static function tried(mixed $body, array $schema): array
    {
        $tried = [];
        $rows = SchemaBranchObserver::observe($body, $schema, OpenApiVersion::V3_1, static function (mixed $copy) use (&$tried): bool {
            $tried[] = json_encode($copy, JSON_THROW_ON_ERROR);

            return true;
        });

        return [$rows, $tried];
    }

    /**
     * The nullable rows only: these cases are about nullable locations.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function nullableRows(mixed $body, array $schema, OpenApiVersion $version): array
    {
        return array_filter(
            SchemaBranchObserver::observe(ObjectConverter::convert($body), $schema, $version),
            static fn(array $row): bool => $row['kind'] === SchemaBranchObserver::KIND_NULLABLE,
        );
    }
}
