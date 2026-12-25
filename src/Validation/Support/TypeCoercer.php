<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use const FILTER_VALIDATE_INT;

use Opis\JsonSchema\Helper;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\RecursiveSchema;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function filter_var;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function preg_match;
use function strtolower;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class TypeCoercer
{
    /**
     * Pick the first primitive type from an OAS 3.1 multi-type declaration,
     * skipping `null`. Returns `null` if no usable string type is found.
     *
     * @param array<int|string, mixed> $types
     */
    public static function firstPrimitiveType(array $types): ?string
    {
        foreach ($types as $candidate) {
            if (is_string($candidate) && $candidate !== 'null') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Whether the value must be an array, once every `allOf` branch has had
     * its say — the same reading {@see self::coerce()} coerces by.
     *
     * @param array<string, mixed> $schema
     */
    public static function isArraySchema(array $schema): bool
    {
        return self::effectiveType($schema) === 'array';
    }

    /**
     * Whether the value must be an object, read the same way as
     * {@see self::isArraySchema()}.
     *
     * @param array<string, mixed> $schema
     */
    public static function isObjectSchema(array $schema): bool
    {
        return self::effectiveType($schema) === 'object';
    }

    /**
     * Whether the schema's top-level type explicitly accepts a JSON object.
     * Handles OAS 3.0 (`type: object`) and OAS 3.1/3.2 (`type: ["object", "null"]`).
     * Composition keywords (`oneOf` / `anyOf` / `allOf`) are intentionally
     * NOT walked — the body validators only coerce an empty PHP array to an
     * empty object for the unambiguous case, so a real type-mismatch error
     * still surfaces for `type: array` schemas.
     *
     * @param array<string, mixed> $schema
     */
    public static function acceptsObject(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        if (is_string($type)) {
            return $type === 'object';
        }

        if (is_array($type)) {
            return in_array('object', $type, true);
        }

        return false;
    }

    /**
     * Shared scalar coercion: string → int/float/bool when the target type is
     * clean, otherwise the original value passes through so opis can report a
     * meaningful type mismatch.
     */
    public static function coercePrimitiveFromType(mixed $value, mixed $type): mixed
    {
        if (!is_string($value) || !is_string($type)) {
            return $value;
        }

        return match ($type) {
            'integer' => self::coerceToInt($value),
            'number' => is_numeric($value) ? (float) $value : $value,
            'boolean' => match (strtolower($value)) {
                'true' => true,
                'false' => false,
                default => $value,
            },
            default => $value,
        };
    }

    /**
     * Conservatively coerce a deserialized parameter value (path, header,
     * query, form field) to the type declared by the schema. When a string is
     * not a clean representation of the target type, the original value is
     * returned unchanged so opis can surface a meaningful type error rather
     * than silently passing.
     *
     * For multi-type schemas (OAS 3.1 `type: ["integer", "null"]`) the first
     * non-`null` primitive type is used as the coercion target. For
     * `type: array`, each item is coerced against the declared `items`
     * schema; for `type: object`, each property against its `properties`
     * entry, or `additionalProperties` for an undeclared name.
     *
     * @param array<string, mixed> $schema
     * @param list<array<string, mixed>> $wrappedFor the array schemas a scalar became a list for on the way here
     */
    public static function coerce(mixed $value, array $schema, array $wrappedFor = []): mixed
    {
        $type = self::effectiveType($schema);

        if ($type === 'array') {
            if (is_array($value)) {
                $value = array_values($value);
                $wrappedFor = [];
            } elseif (in_array($schema, $wrappedFor, true)) {
                // An array of itself: no list around the value would be the last one.
                return $value;
            } else {
                $value = [$value];
                $wrappedFor[] = $schema;
            }

            $itemSchemas = self::itemSchemas($schema);
            if ($itemSchemas === []) {
                return $value;
            }

            $itemSchema = self::conjunction($itemSchemas);

            return array_map(static fn(mixed $item): mixed => self::coerce($item, $itemSchema, $wrappedFor), $value);
        }

        if ($type === 'object' && is_array($value)) {
            foreach ($value as $name => $item) {
                $propertySchemas = self::propertySchemas($schema, (string) $name);
                if ($propertySchemas !== []) {
                    $value[$name] = self::coerce($item, self::conjunction($propertySchemas));
                }
            }

            return $value;
        }

        return self::coercePrimitiveFromType($value, $type);
    }

    /**
     * Coerce a scalar string (from a path / header / query parameter) to int.
     *
     * `filter_var(FILTER_VALIDATE_INT)` is too permissive for contract testing:
     * it accepts leading/trailing whitespace (e.g. "5 " → 5) and a leading
     * sign prefix ("+5" → 5). Accepting those laundering behaviours would
     * silently pass non-canonical values that real servers typically reject,
     * creating silent drift between the test harness and production. Pre-filter
     * with a strict canonical-integer regex: optional leading `-`, then either
     * `0` or a digit string without a leading zero. Anything else falls through
     * unchanged so opis can report a meaningful type error.
     *
     * Overflow is handled the same way: values exceeding PHP_INT_MAX/MIN
     * cause `filter_var` to return `false`, and the original string is
     * returned so opis surfaces the type mismatch.
     */
    public static function coerceToInt(string $value): int|string
    {
        if (preg_match('/^-?(0|[1-9]\d*)$/', $value) !== 1) {
            return $value;
        }

        $result = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($result) ? $result : $value;
    }

    /**
     * The type names the schema and its `allOf` branches jointly allow, or
     * `null` when none of them declares `type` at all. An empty list means the
     * declarations contradict each other: nothing can satisfy the schema, so
     * no coercion is appropriate and the validator reports it.
     *
     * @param array<string, mixed> $schema
     *
     * @return null|list<string>
     */
    public static function typeCandidates(array $schema): ?array
    {
        if (isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            $schema = RecursiveSchema::unfold($schema);
        }
        $candidates = array_key_exists('type', $schema) ? self::typeNames($schema['type']) : null;

        $branches = $schema['allOf'] ?? null;
        if (!is_array($branches)) {
            return $candidates;
        }

        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }

            $branchCandidates = self::typeCandidates($branch);
            if ($branchCandidates === null) {
                continue;
            }

            $candidates = $candidates === null
                ? $branchCandidates
                : self::intersectTypes($candidates, $branchCandidates);
        }

        return $candidates;
    }

    /**
     * Named form fields can live on a reference target kept separate to
     * preserve the scope of unevaluated keywords. Only explicit declarations
     * drive decoding, including for a whole querystring parameter.
     *
     * @param array<string, mixed> $schema
     *
     * @return null|array<string, mixed>
     */
    public static function declaredProperty(array $schema, string $name): ?array
    {
        if (isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            $schema = RecursiveSchema::unfold($schema);
        }
        $properties = $schema['properties'] ?? null;
        $own = is_array($properties) ? $properties[$name] ?? null : null;
        $branches = $schema['allOf'] ?? null;
        if (!is_array($branches)) {
            return is_array($own) ? $own : null;
        }

        $field = is_array($own) ? $own : null;
        $scoped = isset($schema['unevaluatedProperties']) || isset($schema['unevaluatedItems']);
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            if (isset($branch[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
                $branch = RecursiveSchema::unfold($branch);
            }
            if (!$scoped && !isset($branch['unevaluatedProperties']) && !isset($branch['unevaluatedItems'])) {
                continue;
            }
            $fields = $branch['properties'] ?? null;
            if (!is_array($fields) || !is_array($fields[$name] ?? null)) {
                continue;
            }
            // Reconstruct the field's wire shape only. The validator still
            // enforces each constraint in the original branch. Keep type,
            // format and items visible for multipart defaults and JSON parts.
            $other = $fields[$name];
            $shape = ($field ?? []) + $other;
            if (isset($field['type'], $other['type'])) {
                $shape['type'] = self::typeCandidates(['allOf' => [$field, $other]]);
            }
            $field = $shape;
        }

        return $field;
    }

    /**
     * The single type the value must end up as, once every `allOf` branch has
     * had its say. `allOf` is an in-place applicator: every branch constrains
     * this same value, so the effective type is the *intersection* of the
     * declared type sets, not whichever one happens to sit at the top level.
     *
     * Hand-written `{allOf: [{$ref: …}], maximum: 3}` parameter schemas have
     * always had that shape, and reference resolution also produces it for a
     * `$ref` target that declares its own `$schema` and therefore cannot be
     * merged flat. A referrer widening to `type: ["string", "integer"]` over a
     * branch pinned to `integer` is only satisfiable as an integer — reading
     * the top level alone leaves the raw string uncoerced, and a valid request
     * then fails against the branch with a bogus type error.
     *
     * @param array<string, mixed> $schema
     */
    private static function effectiveType(array $schema): ?string
    {
        // Most schemas declare one type, and nothing narrows it.
        $type = $schema['type'] ?? null;
        if (is_string($type) && $type !== 'null' && !isset($schema['allOf']) && !isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            return $type;
        }

        $candidates = self::typeCandidates($schema);

        return $candidates === null ? null : self::firstPrimitiveType($candidates);
    }

    /**
     * Intersect two type sets. `integer` is a subset of `number`, not a
     * sibling of it, so a schema that is `integer` on one side and `number`
     * on the other narrows to `integer` — a plain name comparison would call
     * that unsatisfiable and leave a perfectly valid request uncoerced.
     *
     * @see https://json-schema.org/draft/2020-12/json-schema-validation#name-type
     *
     * @param list<string> $first
     * @param list<string> $second
     *
     * @return list<string>
     */
    private static function intersectTypes(array $first, array $second): array
    {
        $intersection = [];

        foreach ($first as $type) {
            if (in_array($type, $second, true)) {
                $intersection[] = $type;
                continue;
            }

            if (
                ($type === 'number' && in_array('integer', $second, true)) ||
                ($type === 'integer' && in_array('number', $second, true))
            ) {
                $intersection[] = 'integer';
            }
        }

        return self::normalizeTypes($intersection);
    }

    /**
     * Drop the types another member of the set already covers. A union
     * offering both `integer` and `number` is just `number`, and leaving the
     * redundant `integer` in front of it would coerce `3.14` towards an
     * integer, fail, and reject a value the schema accepts.
     *
     * @param list<string> $types
     *
     * @return list<string>
     */
    private static function normalizeTypes(array $types): array
    {
        $types = array_values(array_unique($types));

        if (!in_array('number', $types, true)) {
            return $types;
        }

        return array_values(array_filter($types, static fn(string $type): bool => $type !== 'integer'));
    }

    /**
     * @return null|list<string>
     */
    private static function typeNames(mixed $type): ?array
    {
        if (is_string($type)) {
            return [$type];
        }

        // A malformed `type` constrains nothing we can read; leave the value
        // alone and let the validator report the schema.
        return is_array($type)
            ? self::normalizeTypes(array_values(array_filter($type, is_string(...))))
            : null;
    }

    /**
     * Every `items` schema that applies to this array — the schema's own and
     * each `allOf` branch's. They all constrain the same elements, so the
     * effective item schema is their conjunction; taking whichever one is
     * found first leaves the elements coerced to the wrong type, or not
     * coerced at all.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<array<string, mixed>>
     */
    private static function itemSchemas(array $schema): array
    {
        if (isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            $schema = RecursiveSchema::unfold($schema);
        }
        $schemas = is_array($schema['items'] ?? null) ? [$schema['items']] : [];

        $branches = $schema['allOf'] ?? null;
        if (!is_array($branches)) {
            return $schemas;
        }

        foreach ($branches as $branch) {
            if (is_array($branch)) {
                $schemas = [...$schemas, ...self::itemSchemas($branch)];
            }
        }

        return $schemas;
    }

    /**
     * Every one of them constrains the same value, so hand the conjunction
     * down and let the recursion intersect it. Each is in it once: a schema
     * that says itself twice would double on every level.
     *
     * @param non-empty-list<array<string, mixed>> $schemas
     *
     * @return array<string, mixed>
     */
    private static function conjunction(array $schemas): array
    {
        $distinct = [];
        foreach ($schemas as $schema) {
            if (!in_array($schema, $distinct, true)) {
                $distinct[] = $schema;
            }
        }

        return count($distinct) === 1 ? $distinct[0] : ['allOf' => $distinct];
    }

    /**
     * Every schema that applies to the named property — its `properties`
     * entry and every matching `patternProperties` entry (matched with the
     * regex conversion opis applies), or `additionalProperties` when neither
     * names it — and each `allOf` branch's, for the same reason as
     * {@see self::itemSchemas()}.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<array<string, mixed>>
     */
    private static function propertySchemas(array $schema, string $name): array
    {
        if (isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            $schema = RecursiveSchema::unfold($schema);
        }
        $properties = $schema['properties'] ?? null;
        $own = is_array($properties) && array_key_exists($name, $properties) ? [$properties[$name]] : [];

        $patterns = $schema['patternProperties'] ?? null;
        foreach (is_array($patterns) ? $patterns : [] as $pattern => $patternSchema) {
            if (@preg_match(Helper::patternToRegex((string) $pattern), $name) === 1) {
                $own[] = $patternSchema;
            }
        }

        if ($own === []) {
            $own[] = $schema['additionalProperties'] ?? null;
        }
        $schemas = array_values(array_filter($own, is_array(...)));

        $branches = $schema['allOf'] ?? null;
        if (!is_array($branches)) {
            return $schemas;
        }

        foreach ($branches as $branch) {
            if (is_array($branch)) {
                $schemas = [...$schemas, ...self::propertySchemas($branch, $name)];
            }
        }

        return $schemas;
    }
}
