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
    private const TYPES = ['string', 'number', 'integer', 'boolean', 'object', 'array', 'null'];
    private const SUBSCHEMA = ['items', 'additionalProperties', 'additionalItems', 'not', 'if', 'then', 'else', 'contains', 'propertyNames', 'unevaluatedItems', 'unevaluatedProperties'];
    private const NON_NEGATIVE = ['minLength', 'maxLength', 'minItems', 'maxItems', 'minProperties', 'maxProperties', 'minContains'];
    private const NUMBERS = ['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum'];
    private const STRINGS = ['format', 'contentEncoding', 'contentMediaType'];
    private const DRAFT = '~^https?://json-schema\.org/draft(?:/|-)(06|07|2019-09|2020-12)/schema#?\z~i';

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
            $ok = match (true) {
                $keyword === 'type' => is_string($value) ? in_array($value, self::TYPES, true) : (is_array($value) && $value !== [] && array_is_list($value) && self::all($value, static fn(mixed $type): bool => in_array($type, self::TYPES, true))),
                $keyword === 'enum' => is_array($value) && $value !== [] && array_is_list($value) && self::all($value, self::finite(...)),
                $keyword === 'const' => !isset($schema['enum']) && self::finite($value) && self::constMatchesType($value, $schema['type'] ?? null),
                in_array($keyword, self::STRINGS, true) => is_string($value),
                in_array($keyword, self::NON_NEGATIVE, true) => is_int($value) && $value >= 0,
                $keyword === 'maxContains' => is_int($value) && $value >= 0 && !(is_int($schema['minContains'] ?? null) && $schema['minContains'] > $value),
                $keyword === 'pattern' => is_string($value) && self::pattern($value),
                in_array($keyword, self::NUMBERS, true) => self::number($value),
                $keyword === 'multipleOf' => self::number($value) && $value > 0,
                $keyword === 'uniqueItems' => is_bool($value),
                $keyword === 'required' => self::strings($value),
                in_array($keyword, self::SUBSCHEMA, true) => self::subschema($value),
                $keyword === 'contentSchema' => !is_bool($value) && self::subschema($value),
                $keyword === 'properties', $keyword === 'dependentSchemas' => self::map($value) && self::all(self::members($value), self::subschema(...)),
                $keyword === 'patternProperties' => self::map($value) && self::patternProperties(self::members($value)),
                $keyword === 'dependencies' => self::map($value) && self::all(self::members($value), self::dependency(...)),
                $keyword === 'dependentRequired' => self::map($value) && self::all(self::members($value), self::strings(...)),
                $keyword === 'prefixItems' => is_array($value) && array_is_list($value) && self::all($value, self::subschema(...)),
                $keyword === 'allOf', $keyword === 'anyOf', $keyword === 'oneOf' => self::schemaList($keyword, $value),
                $keyword === '$schema' => $root && is_string($value) && preg_match(self::DRAFT, $value) === 1,
                $keyword === '$comment' => true,
                str_starts_with($keyword, '$'), $keyword === 'definitions' => false,
                default => true,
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

    /** A JSON object as opis receives it. */
    private static function map(mixed $value): bool
    {
        return $value instanceof stdClass || (is_array($value) && $value !== [] && !array_is_list($value));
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
        if (!is_array($value) || $value === [] || !array_is_list($value) || !self::all($value, self::subschema(...))) {
            return false;
        }

        return match ($keyword) {
            'allOf' => !in_array(false, $value, true),
            'oneOf' => count(array_filter($value, static fn(mixed $item): bool => $item === true || ($item instanceof stdClass && get_object_vars($item) === []))) <= 1,
            default => true,
        };
    }

    /** No float opis cannot type: `INF` and `NAN` (YAML `.inf`, `.nan`) anywhere in a value. */
    private static function finite(mixed $value): bool
    {
        if (is_float($value)) {
            return is_finite($value);
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        return !is_array($value) || self::all($value, self::finite(...));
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
