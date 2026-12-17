<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\RuleParity;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Strict\StrictRequiredSchemaWalker;

use function array_diff;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function implode;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;
use function sort;

/**
 * Compares one field's rule constraints with the schema the lookup found.
 *
 * A constraint only the rule has is always reported (`rule_stricter`); one
 * only the schema has is reported (`spec_stricter`) only when the rule side is
 * `complete`, because an unread rule may enforce it; both present but unequal
 * is `different`.
 *
 * @internal Rule-parity implementation detail; not a public contract.
 *
 * @phpstan-import-type Lookup from SchemaFieldLookup
 *
 * @phpstan-type Mismatch array{field: string, keyword: string, rule: ?string, schema: ?string, direction: string}
 * @phpstan-type Unanalysed array{field: string, reason: string}
 */
final class ConstraintComparator
{
    private const TYPE_RULES = [
        'string' => ['string'],
        // Laravel's `array` accepts PHP arrays, which carry both JSON shapes.
        'array' => ['array', 'object'],
        'list' => ['array'],
    ];

    private function __construct() {}

    /**
     * @param Lookup $lookup
     * @param 'body'|'query' $location
     *
     * @return array{mismatches: list<Mismatch>, unanalysed: list<Unanalysed>}
     */
    public static function compare(FieldConstraints $rule, array $lookup, string $location, OpenApiVersion $version): array
    {
        $field = $rule->path;
        if ($lookup['stop'] !== null) {
            return ['mismatches' => [], 'unanalysed' => [['field' => $field, 'reason' => $lookup['stop']]]];
        }
        $raw = $lookup['schema'];
        if ($raw === null) {
            return ['mismatches' => [self::mismatch($field, 'field', $field, null, 'different')], 'unanalysed' => []];
        }

        $schema = self::flatten($raw);
        $types = SchemaFieldLookup::types($schema);
        $mismatches = [];
        $unanalysed = [];
        $emit = static function (string $keyword, ?string $ruleSide, ?string $schemaSide, string $direction) use (&$mismatches, $rule, $field): void {
            if ($direction === 'spec_stricter' && !$rule->complete) {
                return;
            }
            $mismatches[] = self::mismatch($field, $keyword, $ruleSide, $schemaSide, $direction);
        };

        $specRequired = $lookup['required'];
        if ($rule->presence !== 'unknown' && $specRequired !== null && ($rule->presence === 'required') !== $specRequired) {
            $specRequired
                ? $emit('presence', $rule->presence, 'required', 'spec_stricter')
                : $emit('presence', 'required', 'optional', 'rule_stricter');
        }

        if ($location === 'body') {
            $specNullable = self::schemaNullable($raw, $schema, $types, $version);
            if ($rule->nullable !== null && $specNullable !== null && $rule->nullable !== $specNullable) {
                $rule->nullable
                    ? $emit('nullable', 'nullable', 'not nullable', 'spec_stricter')
                    : $emit('nullable', 'not nullable', 'nullable', 'rule_stricter');
            }
            self::compareType($rule, $schema, $types, $emit);
        }

        self::compareEnum($rule, $schema, $emit);

        if ($rule->min !== null || $rule->max !== null || $rule->complete) {
            $family = self::sizeFamily($rule->sizeOf, $types);
            if (is_string($family)) {
                if ($rule->min !== null || $rule->max !== null) {
                    $unanalysed[] = ['field' => $field, 'reason' => $family];
                }
            } else {
                self::compareBound('min', $rule->min, $family[0], $schema, $emit);
                self::compareBound('max', $rule->max, $family[1], $schema, $emit);
            }
        }

        return ['mismatches' => $mismatches, 'unanalysed' => $unanalysed];
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $types
     * @param callable(string, ?string, ?string, string): void $emit
     */
    private static function compareType(FieldConstraints $rule, array $schema, array $types, callable $emit): void
    {
        $schemaSide = $types === [] ? null : 'type: ' . implode('|', $types);
        if ($rule->type === null) {
            if ($schemaSide !== null) {
                $emit('type', null, $schemaSide, 'spec_stricter');
            }

            return;
        }
        if ($schemaSide === null) {
            // An untyped enum still fixes the values; the enum check covers it.
            if (!array_key_exists('enum', $schema) && !array_key_exists('const', $schema)) {
                $emit('type', $rule->type, null, 'rule_stricter');
            }

            return;
        }
        if (array_diff($types, self::TYPE_RULES[$rule->type]) !== []) {
            $emit('type', $rule->type, $schemaSide, 'different');
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param callable(string, ?string, ?string, string): void $emit
     */
    private static function compareEnum(FieldConstraints $rule, array $schema, callable $emit): void
    {
        $values = array_key_exists('const', $schema) ? [$schema['const']] : ($schema['enum'] ?? null);
        $specEnum = null;
        if (is_array($values)) {
            // A null member is the nullable check's business, not the value set's.
            $specEnum = self::normaliseSet(array_map(self::stringify(...), array_values(array_filter($values, static fn(mixed $v): bool => $v !== null))));
            $specEnum = $specEnum === [] ? null : $specEnum;
        }
        $ruleEnum = $rule->enum === null ? null : self::normaliseSet($rule->enum);
        if ($ruleEnum === $specEnum) {
            return;
        }
        $ruleSide = $ruleEnum === null ? null : 'in:' . implode(',', $ruleEnum);
        $schemaSide = $specEnum === null ? null : 'enum: [' . implode(', ', $specEnum) . ']';
        $emit('enum', $ruleSide, $schemaSide, self::direction($ruleSide, $schemaSide));
    }

    /**
     * @param array<string, mixed> $schema
     * @param callable(string, ?string, ?string, string): void $emit
     */
    private static function compareBound(string $keyword, null|float|int $ruleValue, string $schemaKeyword, array $schema, callable $emit): void
    {
        $ruleSide = $ruleValue === null ? null : $keyword . ':' . (string) $ruleValue;
        if ($schemaKeyword === 'minimum' || $schemaKeyword === 'maximum') {
            $exclusiveKeyword = $schemaKeyword === 'minimum' ? 'exclusiveMinimum' : 'exclusiveMaximum';
            $exclusive = $schema[$exclusiveKeyword] ?? null;
            // 3.1 writes the bound itself; 3.0 flags `minimum` / `maximum` with `true`.
            $bound = $exclusive === true ? ($schema[$schemaKeyword] ?? null) : $exclusive;
            if (is_int($bound) || is_float($bound)) {
                $emit($keyword, $ruleSide, $exclusiveKeyword . ': ' . (string) $bound, $ruleSide === null ? 'spec_stricter' : 'different');

                return;
            }
        }
        $specValue = $schema[$schemaKeyword] ?? null;
        $specValue = is_int($specValue) || is_float($specValue) ? $specValue : null;
        if ($ruleValue === null && $specValue === null) {
            return;
        }
        if ($ruleValue !== null && $specValue !== null && (float) $ruleValue === (float) $specValue) {
            return;
        }
        $schemaSide = $specValue === null ? null : $schemaKeyword . ': ' . (string) $specValue;
        $emit($keyword, $ruleSide, $schemaSide, self::direction($ruleSide, $schemaSide));
    }

    /**
     * Which schema keywords a rule's min/max measure, in Laravel `getSize()`
     * order, or the reason they cannot be compared.
     *
     * @param list<string> $types
     *
     * @return array{string, string}|string
     */
    private static function sizeFamily(?string $sizeOf, array $types): array|string
    {
        return match ($sizeOf) {
            'numeric' => ['minimum', 'maximum'],
            'array' => in_array('object', $types, true) && !in_array('array', $types, true)
                ? ['minProperties', 'maxProperties']
                : ['minItems', 'maxItems'],
            'string' => ['minLength', 'maxLength'],
            'file' => 'not_compared',
            default => match (true) {
                $types === ['string'] => ['minLength', 'maxLength'],
                $types === ['array'] => ['minItems', 'maxItems'],
                // Without a numeric rule Laravel measures a number's string length.
                $types !== [] && array_diff($types, ['integer', 'number']) === [] => 'size_without_numeric_rule',
                default => 'size_without_type',
            },
        };
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $schema
     * @param list<string> $types
     */
    private static function schemaNullable(array $raw, array $schema, array $types, OpenApiVersion $version): ?bool
    {
        if ($version === OpenApiVersion::V3_0) {
            if (($schema['nullable'] ?? false) === true) {
                return true;
            }
        } elseif (is_array($schema['type'] ?? null) && in_array('null', $schema['type'], true)) {
            return true;
        }
        // The lookup leaves only foldable unions at the leaf, so a fold means a null branch.
        if (StrictRequiredSchemaWalker::foldNullableUnions($raw) !== $raw) {
            return true;
        }
        $values = array_key_exists('const', $schema) ? [$schema['const']] : ($schema['enum'] ?? null);
        if (is_array($values)) {
            return in_array(null, $values, true);
        }

        // An untyped schema accepts null, but reading that as "nullable" would
        // flag every loosely written spec; leave it undecided.
        return $types === [] ? null : false;
    }

    /**
     * Merge a node with its `allOf` branches (and a folded nullable union's
     * remaining branch) so keywords can be read from one array.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function flatten(array $schema): array
    {
        $schema = StrictRequiredSchemaWalker::foldNullableUnions($schema);
        $branches = $schema['allOf'] ?? null;
        unset($schema['allOf']);
        $merged = [];
        if (is_array($branches)) {
            foreach ($branches as $branch) {
                if (is_array($branch)) {
                    $merged = [...$merged, ...self::flatten($branch)];
                }
            }
        }

        return [...$merged, ...$schema];
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function normaliseSet(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    private static function stringify(mixed $value): string
    {
        return is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function direction(?string $ruleSide, ?string $schemaSide): string
    {
        return match (true) {
            $schemaSide === null => 'rule_stricter',
            $ruleSide === null => 'spec_stricter',
            default => 'different',
        };
    }

    /**
     * @return Mismatch
     */
    private static function mismatch(string $field, string $keyword, ?string $ruleSide, ?string $schemaSide, string $direction): array
    {
        return ['field' => $field, 'keyword' => $keyword, 'rule' => $ruleSide, 'schema' => $schemaSide, 'direction' => $direction];
    }
}
