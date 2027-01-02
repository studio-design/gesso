<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use stdClass;
use Studio\Gesso\Spec\OpenApiSchemaConverter;

use function array_filter;
use function array_is_list;
use function count;
use function fmod;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function preg_match;
use function str_contains;
use function str_starts_with;

/**
 * A cheap pass over a converted schema that answers whether opis could fail
 * to parse it, so `gesso doctor` calls {@see SchemaValidatorRunner::compile()}
 * only on the few schemas that might. `false` must mean compile() does not
 * throw; `true` may be wrong and only costs the compile.
 *
 * It mirrors the parse-time checks of opis' keyword parsers under
 * {@see SchemaValidatorRunner::newParser()}, taking the strictest of the
 * drafts, and treats every `$` keyword but `$comment` (and the root
 * `$schema`) as a suspect. Values are read as {@see ObjectConverter} hands
 * them to opis: a non-empty map or `stdClass` is an object, a list or `[]` an
 * array. The `UnparsableSchemaScreenTest` conformance test checks the
 * invariant against compile() itself.
 *
 * @internal Implementation detail of `gesso doctor`.
 */
final class UnparsableSchemaScreen
{
    private const TYPES = ['string' => true, 'number' => true, 'integer' => true, 'boolean' => true, 'object' => true, 'array' => true, 'null' => true];
    private const DRAFT = '~^https?://json-schema\.org/draft(?:/|-)(06|07|2019-09|2020-12)/schema#?\z~i';

    /** What each keyword opis parses must hold; any other keyword is not read. */
    private const KIND = [
        'type' => 'type', 'enum' => 'enum', 'const' => 'const',
        'format' => 'string', 'contentEncoding' => 'string', 'contentMediaType' => 'string',
        'minLength' => 'count', 'maxLength' => 'count', 'minItems' => 'count', 'maxItems' => 'count',
        'minProperties' => 'count', 'maxProperties' => 'count', 'minContains' => 'count', 'maxContains' => 'maxContains',
        'pattern' => 'pattern',
        'minimum' => 'number', 'maximum' => 'number', 'exclusiveMinimum' => 'number', 'exclusiveMaximum' => 'number',
        'multipleOf' => 'multipleOf', 'uniqueItems' => 'bool', 'required' => 'strings',
        'items' => 'schema', 'additionalProperties' => 'schema', 'additionalItems' => 'schema', 'not' => 'schema', 'if' => 'schema',
        'then' => 'schema', 'else' => 'schema', 'contains' => 'schema', 'propertyNames' => 'schema',
        'unevaluatedItems' => 'schema', 'unevaluatedProperties' => 'schema', 'contentSchema' => 'objectSchema',
        'properties' => 'schemas', 'dependentSchemas' => 'schemas', 'patternProperties' => 'patternProperties',
        'dependencies' => 'dependencies', 'dependentRequired' => 'dependentRequired', 'prefixItems' => 'prefixItems',
        'allOf' => 'allOf', 'anyOf' => 'anyOf', 'oneOf' => 'oneOf',
        '$schema' => 'draft', '$comment' => 'any', 'definitions' => 'suspect',
    ];

    /** @param array<mixed> $converted a schema {@see OpenApiSchemaConverter::convert()} returned */
    public static function mayFail(array $converted): bool
    {
        return !self::clean($converted, true);
    }

    /** @param array<mixed> $schema */
    private static function clean(array $schema, bool $root = false): bool
    {
        foreach ($schema as $keyword => $value) {
            $keyword = (string) $keyword;
            $kind = self::KIND[$keyword] ?? (str_starts_with($keyword, '$') ? 'suspect' : 'any');
            $ok = match ($kind) {
                // opis registers the `$id` / `$anchor` of every object in the schema, data included.
                'any' => !is_array($value) && !$value instanceof stdClass || self::plainData($value),
                'type' => is_string($value) ? isset(self::TYPES[$value]) : self::typeList($value),
                'enum' => is_array($value) && $value !== [] && array_is_list($value) && self::plainData($value),
                'const' => !isset($schema['enum']) && self::plainData($value) && self::constMatchesType($value, $schema['type'] ?? null),
                'string' => is_string($value),
                'count' => is_int($value) && $value >= 0,
                'maxContains' => is_int($value) && $value >= 0 && !(is_int($schema['minContains'] ?? null) && $schema['minContains'] > $value),
                'pattern' => is_string($value) && self::pattern($value),
                'number' => self::number($value),
                'multipleOf' => self::number($value) && $value > 0,
                'bool' => is_bool($value),
                'strings' => self::strings($value),
                'schema' => self::subschema($value),
                'objectSchema' => !is_bool($value) && self::subschema($value),
                'schemas' => self::map($value) && self::subschemas(self::members($value)),
                'patternProperties' => self::map($value) && self::patternProperties(self::members($value)),
                'dependencies' => self::map($value) && self::all(self::members($value), self::dependency(...)),
                'dependentRequired' => self::map($value) && self::all(self::members($value), self::strings(...)),
                'prefixItems' => is_array($value) && array_is_list($value) && self::subschemas($value),
                'allOf', 'anyOf', 'oneOf' => self::schemaList($kind, $value),
                'draft' => $root && is_string($value) && preg_match(self::DRAFT, $value) === 1,
                default => false,
            };
            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $values
     * @param callable(mixed): bool $check
     */
    private static function all(array $values, callable $check): bool
    {
        foreach ($values as $value) {
            if (!$check($value)) {
                return false;
            }
        }

        return true;
    }

    private static function typeList(mixed $value): bool
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $type) {
            if (!is_string($type) || !isset(self::TYPES[$type])) {
                return false;
            }
        }

        return true;
    }

    /** @param array<mixed> $values */
    private static function subschemas(array $values): bool
    {
        foreach ($values as $value) {
            if (!self::subschema($value)) {
                return false;
            }
        }

        return true;
    }

    private static function subschema(mixed $value): bool
    {
        if (is_bool($value)) {
            return true;
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);

            // `{}` passes every value; opis accepts it as it does `true`.
            return $value === [] || (!array_is_list($value) && self::clean($value));
        }

        return is_array($value) && $value !== [] && !array_is_list($value) && self::clean($value);
    }

    /** A JSON object as {@see ObjectConverter::convertSchema()} hands it to opis: a non-empty stdClass was a list. */
    private static function map(mixed $value): bool
    {
        return $value instanceof stdClass ? get_object_vars($value) === [] : is_array($value) && $value !== [];
    }

    /** @return array<mixed> */
    private static function members(mixed $map): array
    {
        return $map instanceof stdClass ? get_object_vars($map) : (array) $map;
    }

    private static function strings(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && self::all($value, is_string(...));
    }

    private static function number(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    /** Opis' `Helper::isValidPattern()`. */
    private static function pattern(string $pattern): bool
    {
        return !str_contains($pattern, '\Z') && @preg_match("\x07{$pattern}\x07u", '') !== false;
    }

    /** @param array<mixed> $properties */
    private static function patternProperties(array $properties): bool
    {
        foreach ($properties as $pattern => $schema) {
            if (!self::pattern((string) $pattern) || !self::subschema($schema)) {
                return false;
            }
        }

        return true;
    }

    private static function dependency(mixed $value): bool
    {
        return is_bool($value) || $value === [] || ($value instanceof stdClass ? self::subschema($value) : (is_array($value) && (array_is_list($value) ? self::strings($value) : self::clean($value))));
    }

    private static function schemaList(string $keyword, mixed $value): bool
    {
        if (!is_array($value) || $value === [] || !array_is_list($value) || !self::subschemas($value)) {
            return false;
        }

        return match ($keyword) {
            'allOf' => !in_array(false, $value, true),
            'oneOf' => count(array_filter($value, static fn(mixed $item): bool => $item === true || ($item instanceof stdClass && get_object_vars($item) === []))) <= 1,
            default => true,
        };
    }

    /**
     * A value opis reads as plain data: no float it cannot type (`INF`,
     * `NAN`: YAML `.inf`, `.nan`), and no object with a string `$id` or
     * `$anchor`, which opis' loader registers as a schema identifier
     * wherever it sits and rejects when repeated.
     */
    private static function plainData(mixed $value): bool
    {
        if (is_float($value)) {
            return is_finite($value);
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
            if (is_string($value['$id'] ?? null) || is_string($value['$anchor'] ?? null)) {
                return false;
            }
        } elseif (is_array($value) && $value !== [] && !array_is_list($value) && (is_string($value['$id'] ?? null) || is_string($value['$anchor'] ?? null))) {
            return false;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::plainData($item)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Opis rejects a `const` the sibling `type` cannot hold. */
    private static function constMatchesType(mixed $value, mixed $type): bool
    {
        if ($type === null) {
            return true;
        }
        $actual = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => fmod($value, 1.0) === 0.0 ? 'integer' : 'number',
            is_string($value) => 'string',
            $value instanceof stdClass => 'object',
            is_array($value) => $value === [] || array_is_list($value) ? 'array' : 'object',
            default => null,
        };
        $allowed = is_array($type) ? $type : [$type];

        return in_array($actual, $allowed, true) || ($actual === 'integer' && in_array('number', $allowed, true));
    }
}
