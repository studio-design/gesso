<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\RuleParity;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\RecursiveSchema;

use function array_diff;
use function array_filter;
use function array_intersect;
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
use function str_starts_with;

/**
 * Compares one field's rule constraints with the schema the lookup found.
 *
 * A constraint only the rule has is always reported (`rule_stricter`); one
 * only the schema has is reported (`spec_stricter`) only when the rule side is
 * `complete`, because an unread rule may enforce it; both present but unequal
 * is `different`. Presence and nullability do not need `complete`: the rule
 * side says when it cannot tell.
 *
 * @internal Rule-parity implementation detail; not a public contract.
 *
 * @phpstan-import-type Lookup from SchemaFieldLookup
 *
 * @phpstan-type Mismatch array{field: string, keyword: string, rule: ?string, schema: ?string, direction: string}
 * @phpstan-type Unanalysed array{field: string, reason: string}
 * @phpstan-type Conjoined array{type?: list<string>, enum?: list<string>, bounds: array<string, array{float|int, bool}>}
 */
final class ConstraintComparator
{
    private const TYPE_RULES = [
        'string' => ['string'],
        // Laravel's `array` accepts PHP arrays, which carry both JSON shapes.
        'array' => ['array', 'object'],
        'list' => ['array'],
        'integer' => ['integer'],
        'number' => ['integer', 'number'],
        'boolean' => ['boolean'],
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

        $schema = self::conjoin(SchemaFieldLookup::conjuncts($raw));
        if ($schema === null) {
            // allOf branches that no value satisfies leave nothing to compare with.
            return ['mismatches' => [], 'unanalysed' => [['field' => $field, 'reason' => 'not_compared']]];
        }
        $types = $schema['type'] ?? [];
        $mismatches = [];
        $unanalysed = [];
        $emit = static function (string $keyword, ?string $ruleSide, ?string $schemaSide, string $direction) use (&$mismatches, $rule, $field): void {
            if ($direction === 'spec_stricter' && !$rule->complete && $keyword !== 'presence' && $keyword !== 'nullable') {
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
            $specNullable = self::acceptsNull($raw, $version);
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
                // `required` rejects '' and [], as a minimum length or count of 1 does.
                $coveredByRequired = $rule->rejectsEmpty && $rule->min === null && $family[0] !== 'minimum' &&
                    (float) ($schema['bounds'][$family[0]][0] ?? 0) <= 1.0;
                if (!$coveredByRequired) {
                    self::compareBound('min', $rule->min, $family[0], $schema, $emit);
                }
                self::compareBound('max', $rule->max, $family[1], $schema, $emit);
            }
        }

        return ['mismatches' => $mismatches, 'unanalysed' => $unanalysed];
    }

    /**
     * @param Conjoined $schema
     * @param list<string> $types
     * @param callable(string, ?string, ?string, string): void $emit
     */
    private static function compareType(FieldConstraints $rule, array $schema, array $types, callable $emit): void
    {
        // A value set on the rule side already fixes the type of what passes.
        if ($rule->type === 'scalar' || ($rule->type === null && $rule->enum !== null)) {
            return;
        }
        $schemaSide = $types === [] ? null : 'type: ' . implode('|', $types);
        if ($rule->type === null) {
            if ($schemaSide !== null) {
                $emit('type', null, $schemaSide, 'spec_stricter');
            }

            return;
        }
        if ($schemaSide === null) {
            // An untyped enum still fixes the values; the enum check covers it.
            if (!isset($schema['enum'])) {
                $emit('type', $rule->type, null, 'rule_stricter');
            }

            return;
        }
        if (array_diff($types, self::TYPE_RULES[$rule->type]) !== []) {
            $emit('type', $rule->type, $schemaSide, 'different');
        }
    }

    /**
     * @param Conjoined $schema
     * @param callable(string, ?string, ?string, string): void $emit
     */
    private static function compareEnum(FieldConstraints $rule, array $schema, callable $emit): void
    {
        $specEnum = isset($schema['enum']) ? self::normaliseSet($schema['enum']) : null;
        $ruleEnum = $rule->enum === null ? null : self::normaliseSet($rule->enum);
        if ($ruleEnum === $specEnum) {
            return;
        }
        $ruleSide = $ruleEnum === null ? null : 'in:' . implode(',', $ruleEnum);
        $schemaSide = $specEnum === null ? null : 'enum: [' . implode(', ', $specEnum) . ']';
        $emit('enum', $ruleSide, $schemaSide, self::direction($ruleSide, $schemaSide));
    }

    /**
     * @param Conjoined $schema
     * @param callable(string, ?string, ?string, string): void $emit
     */
    private static function compareBound(string $keyword, null|float|int $ruleValue, string $schemaKeyword, array $schema, callable $emit): void
    {
        $ruleSide = $ruleValue === null ? null : $keyword . ':' . (string) $ruleValue;
        $bound = $schema['bounds'][$schemaKeyword] ?? null;
        if ($bound === null) {
            if ($ruleSide !== null) {
                $emit($keyword, $ruleSide, null, 'rule_stricter');
            }

            return;
        }
        [$specValue, $exclusive] = $bound;
        if ($exclusive) {
            $exclusiveKeyword = $schemaKeyword === 'minimum' ? 'exclusiveMinimum' : 'exclusiveMaximum';
            $emit($keyword, $ruleSide, $exclusiveKeyword . ': ' . (string) $specValue, $ruleSide === null ? 'spec_stricter' : 'different');

            return;
        }
        if ($ruleValue !== null && (float) $ruleValue === (float) $specValue) {
            return;
        }
        $emit($keyword, $ruleSide, $schemaKeyword . ': ' . (string) $specValue, $ruleSide === null ? 'spec_stricter' : 'different');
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
     * Whether null passes every constraint of the schema, or null when nothing
     * in it speaks to null: an untyped schema accepts null, but reading that
     * as "nullable" would flag every loosely written spec.
     *
     * @param array<string, mixed> $schema
     */
    private static function acceptsNull(array $schema, OpenApiVersion $version): ?bool
    {
        $verdicts = [];
        $type = $schema['type'] ?? null;
        if (is_string($type) || is_array($type)) {
            $verdicts[] = in_array('null', (array) $type, true) ||
                ($version === OpenApiVersion::V3_0 && ($schema['nullable'] ?? false) === true);
        }
        if (array_key_exists('const', $schema)) {
            $verdicts[] = $schema['const'] === null;
        } elseif (is_array($schema['enum'] ?? null)) {
            $verdicts[] = in_array(null, $schema['enum'], true);
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            $verdict = is_array($branch) ? self::acceptsNull(RecursiveSchema::unfold($branch), $version) : null;
            if ($verdict !== null) {
                $verdicts[] = $verdict;
            }
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (!is_array($schema[$keyword] ?? null)) {
                continue;
            }
            $accepted = false;
            foreach ($schema[$keyword] as $branch) {
                // A branch that says nothing about null accepts it.
                $accepted = $accepted || (is_array($branch) && self::acceptsNull(RecursiveSchema::unfold($branch), $version) !== false);
            }
            $verdicts[] = $accepted;
        }

        return $verdicts === [] ? null : !in_array(false, $verdicts, true);
    }

    /**
     * Read every conjunct's constraints as one: types and enums intersect,
     * lower bounds take the highest and upper bounds the lowest, and an
     * exclusive bound wins a tie with an inclusive one. Null when no value
     * can satisfy all of them.
     *
     * @param list<array<string, mixed>> $nodes
     *
     * @return null|Conjoined
     */
    private static function conjoin(array $nodes): ?array
    {
        $out = ['bounds' => []];
        foreach ($nodes as $node) {
            $types = SchemaFieldLookup::types($node);
            if ($types !== []) {
                $out['type'] = isset($out['type']) ? self::intersectTypes($out['type'], $types) : $types;
                if ($out['type'] === []) {
                    return null;
                }
            }
            $values = array_key_exists('const', $node) ? [$node['const']] : ($node['enum'] ?? null);
            if (is_array($values)) {
                // A null member is the nullable check's business, not the value set's.
                $set = array_values(array_unique(array_map(self::stringify(...), array_filter($values, static fn(mixed $v): bool => $v !== null))));
                if ($set !== []) {
                    $out['enum'] = isset($out['enum']) ? array_values(array_intersect($out['enum'], $set)) : $set;
                    if ($out['enum'] === []) {
                        return null;
                    }
                }
            }
            foreach (['minLength', 'minItems', 'minProperties', 'maxLength', 'maxItems', 'maxProperties'] as $keyword) {
                $value = $node[$keyword] ?? null;
                if (is_int($value) || is_float($value)) {
                    $out['bounds'][$keyword] = self::tighter($out['bounds'][$keyword] ?? null, [$value, false], str_starts_with($keyword, 'min'));
                }
            }
            foreach (['minimum' => 'exclusiveMinimum', 'maximum' => 'exclusiveMaximum'] as $keyword => $exclusiveKeyword) {
                $inclusive = $node[$keyword] ?? null;
                $exclusive = $node[$exclusiveKeyword] ?? null;
                $candidates = [];
                if ($exclusive === true) {
                    // 3.0 flags `minimum` / `maximum` itself as exclusive.
                    $candidates[] = is_int($inclusive) || is_float($inclusive) ? [$inclusive, true] : null;
                } else {
                    $candidates[] = is_int($inclusive) || is_float($inclusive) ? [$inclusive, false] : null;
                    $candidates[] = is_int($exclusive) || is_float($exclusive) ? [$exclusive, true] : null;
                }
                foreach ($candidates as $candidate) {
                    if ($candidate !== null) {
                        $out['bounds'][$keyword] = self::tighter($out['bounds'][$keyword] ?? null, $candidate, $keyword === 'minimum');
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param null|array{float|int, bool} $current
     * @param array{float|int, bool} $candidate
     *
     * @return array{float|int, bool}
     */
    private static function tighter(?array $current, array $candidate, bool $lower): array
    {
        if ($current === null || ($lower ? $candidate[0] > $current[0] : $candidate[0] < $current[0])) {
            return $candidate;
        }

        return (float) $candidate[0] === (float) $current[0] ? [$current[0], $current[1] || $candidate[1]] : $current;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<string>
     */
    private static function intersectTypes(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $type) {
            if (in_array($type, $b, true)) {
                $out[] = $type;
            } elseif (($type === 'integer' && in_array('number', $b, true)) || ($type === 'number' && in_array('integer', $b, true))) {
                // An integer is a number, so the overlap is the integers.
                $out[] = 'integer';
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function normaliseSet(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values, SORT_STRING);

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
