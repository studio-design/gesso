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

use function array_filter;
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

        foreach ([['type' => 'string', 'format' => 'date-time'], ['type' => 'object', 'required' => ['id']], ['type' => 'string', 'writeOnly' => true], false] as $child) {
            $this->assertSame(['absent' => true], $outcomes($child));
        }
        $this->assertSame(0, $calls, 'nothing was validated');

        foreach ([[], true, ['type' => 'string', 'maxLength' => 3, 'x-note' => 1], ['type' => 'string', 'format' => 'date-time', 'example' => '2026-01-01T00:00:00Z']] as $child) {
            $this->assertSame(['absent' => true, 'present' => false], $outcomes($child));
        }
        $this->assertSame(4, $calls);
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
