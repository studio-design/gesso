<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\SchemaBranchObserver;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Support\ObjectConverter;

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
            self::observe(['a' => null], $schema, OpenApiVersion::V3_0),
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
            self::observe(['a' => 'x', 'b' => 'y'], $schema, OpenApiVersion::V3_1),
        );
    }

    #[Test]
    public function an_absent_property_is_not_observed(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => self::NULLABLE_31]];

        $this->assertSame([], self::observe(['b' => 1], $schema, OpenApiVersion::V3_1));
    }

    #[Test]
    public function list_items_share_one_pointer_and_property_names_are_escaped(): void
    {
        $schema = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a/b~c' => self::NULLABLE_31]]];

        $this->assertSame(
            ['/items/properties/a~1b~0c/type' => ['kind' => 'nullable', 'outcomes' => ['non_null' => true, 'null' => true]]],
            self::observe([['a/b~c' => 'x'], ['a/b~c' => null]], $schema, OpenApiVersion::V3_1),
        );
    }

    /** @param array<string, mixed> $schema */
    #[Test]
    #[DataProvider('provideLocations_under_keywords_that_can_rule_out_a_side_are_skippedCases')]
    public function locations_under_keywords_that_can_rule_out_a_side_are_skipped(array $schema): void
    {
        $body = ($schema['type'] ?? null) === 'array' ? ['x', null] : ['a' => null];

        $this->assertSame([], self::observe($body, $schema, OpenApiVersion::V3_1));
    }

    #[Test]
    public function oas_30_nullable_without_a_type_is_skipped(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['nullable' => true]]];

        $this->assertSame([], self::observe(['a' => null], $schema, OpenApiVersion::V3_0));
    }

    #[Test]
    public function a_null_root_against_a_nullable_root_is_observed(): void
    {
        $this->assertSame(
            ['/type' => ['kind' => 'nullable', 'outcomes' => ['non_null' => false, 'null' => true]]],
            self::observe(null, ['type' => ['object', 'null']], OpenApiVersion::V3_2),
        );
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function observe(mixed $body, array $schema, OpenApiVersion $version): array
    {
        return SchemaBranchObserver::observe(ObjectConverter::convert($body), $schema, $version);
    }
}
