<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use stdClass;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiRefResolver;

use function array_diff;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;
use function property_exists;

/**
 * Walks one validated response body against its media-type schema and
 * records which side of each nullable location the body took (issue #742,
 * first increment: the `nullable` kind only).
 *
 * The walk follows plain `properties` and homogeneous `items` only, and stops
 * at any node that carries a keyword which can make one side impossible
 * (combiners, `enum`, `const`, `discriminator`, …): there, "never null" could
 * be a property of the schema rather than a gap in the tests. No branch is
 * re-validated, so the cost is one walk over the body.
 *
 * @internal Owned by {@see SchemaBranchTracker}'s recording path.
 *
 * @phpstan-import-type SchemaBranchRow from SchemaBranchTracker
 */
final class SchemaBranchObserver
{
    public const KIND_NULLABLE = 'nullable';
    public const NULL = 'null';
    public const NON_NULL = 'non_null';

    /**
     * Keywords that stop the walk at their node. Each can make one side of a
     * nullable location below it impossible, or selects a subschema this
     * walk does not evaluate.
     */
    private const STOP_KEYWORDS = [
        'allOf' => true, 'anyOf' => true, 'oneOf' => true, 'not' => true,
        'if' => true, 'then' => true, 'else' => true,
        'dependentSchemas' => true, 'dependencies' => true, 'patternProperties' => true,
        'contains' => true, 'minContains' => true, 'maxContains' => true,
        'enum' => true, 'const' => true, 'discriminator' => true, '$ref' => true, '$dynamicRef' => true, '$recursiveRef' => true,
    ];

    private function __construct() {}

    /**
     * @param mixed $body the value the validator accepted: objects as `stdClass`, lists as arrays
     * @param array<array-key, mixed> $schema the `$ref`-inlined media-type schema
     *
     * @return array<string, SchemaBranchRow> schema pointer => row
     */
    public static function observe(mixed $body, array $schema, OpenApiVersion $version): array
    {
        $rows = [];
        self::visit($schema, '', $body, $version === OpenApiVersion::V3_0, $rows);

        return $rows;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, SchemaBranchRow> $rows
     */
    private static function visit(array $node, string $pointer, mixed $value, bool $isOas30, array &$rows): void
    {
        if (array_intersect_key($node, self::STOP_KEYWORDS) !== []) {
            return;
        }

        $nullablePointer = self::nullablePointer($node, $pointer, $isOas30);
        if ($nullablePointer !== null) {
            $rows[$nullablePointer] ??= [
                'kind' => self::KIND_NULLABLE,
                'outcomes' => [self::NON_NULL => false, self::NULL => false],
            ];
            $rows[$nullablePointer]['outcomes'][$value === null ? self::NULL : self::NON_NULL] = true;
        }

        if ($value instanceof stdClass && is_array($node['properties'] ?? null)) {
            foreach ($node['properties'] as $name => $child) {
                $name = (string) $name;
                // property_exists: a present `null` is an observation, an absent key is not.
                if (is_array($child) && property_exists($value, $name)) {
                    self::visit($child, $pointer . '/properties/' . OpenApiRefResolver::escapePointerSegment($name), $value->{$name}, $isOas30, $rows);
                }
            }

            return;
        }

        $items = $node['items'] ?? null;
        if (
            is_array($value) && array_is_list($value) &&
            is_array($items) && ($items === [] || !array_is_list($items)) &&
            !array_key_exists('prefixItems', $node)
        ) {
            foreach ($value as $element) {
                self::visit($items, $pointer . '/items', $element, $isOas30, $rows);
            }
        }
    }

    /**
     * The location of a nullable declaration whose both sides the schema
     * allows, or null. OpenAPI 3.0: `nullable: true` next to a non-null
     * `type`; 3.1+: a `type` list holding "null" and another type.
     *
     * @param array<array-key, mixed> $node
     */
    private static function nullablePointer(array $node, string $pointer, bool $isOas30): ?string
    {
        $type = $node['type'] ?? null;
        if ($isOas30) {
            return ($node['nullable'] ?? null) === true && is_string($type) && $type !== 'null'
                ? $pointer . '/nullable'
                : null;
        }

        return is_array($type) && in_array('null', $type, true) && array_diff($type, ['null']) !== []
            ? $pointer . '/type'
            : null;
    }
}
