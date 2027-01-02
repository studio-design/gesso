<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use Opis\JsonSchema\Helper;
use stdClass;
use Studio\Gesso\Internal\SpecDocumentDecoder;

use function array_is_list;
use function array_map;
use function array_values;
use function get_object_vars;
use function is_array;
use function is_object;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ObjectConverter
{
    /** Schema keywords whose value is a map from names to schemas or to lists of names. */
    public const SCHEMA_MAP_KEYWORDS = [
        'properties' => true,
        'patternProperties' => true,
        'dependencies' => true,
        'dependentSchemas' => true,
        'dependentRequired' => true,
        '$defs' => true,
        'definitions' => true,
    ];

    /** Schema keywords whose value is data. */
    private const SCHEMA_DATA_KEYWORDS = ['const' => true, 'enum' => true, 'default' => true, 'example' => true, 'examples' => true];

    /**
     * Recursively convert PHP arrays to stdClass objects, matching the
     * behaviour of json_decode(json_encode($data)) without the intermediate
     * JSON string allocation.
     *
     * Associative arrays (including those with numeric string keys like "200")
     * become stdClass. Lists and empty arrays remain arrays. Other non-array
     * values pass through unchanged.
     *
     * Every stdClass in the result is new, including those copied from a
     * stdClass in `$value`, so a caller that changes the result (the
     * schema-branch observer edits copies of a body) never changes `$value`.
     */
    public static function convert(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            // Public properties only: what json_encode() would see.
            $value = get_object_vars($value);
        } elseif (!is_array($value)) {
            return $value;
        } elseif (array_is_list($value)) {
            // A new list, so an element held by reference is never written through.
            return array_map(self::convert(...), $value);
        }

        $object = new stdClass();
        foreach ($value as $key => $item) {
            // A call per scalar would cost more than the check.
            $object->{$key} = is_array($item) || is_object($item) ? self::convert($item) : $item;
        }

        return $object;
    }

    /**
     * {@see self::convert()} for a schema. A map whose names are `0`, `1`, …
     * is a list in PHP, so the keyword decides that it is an object. A list
     * written in the document arrives as a non-empty stdClass from the
     * {@see SpecDocumentDecoder} and stays a list, which opis rejects.
     */
    public static function convertSchema(mixed $schema): mixed
    {
        if (!is_array($schema)) {
            return self::convert($schema);
        }
        if (array_is_list($schema)) {
            return array_map(self::convertSchema(...), $schema);
        }

        $object = new stdClass();
        foreach ($schema as $key => $item) {
            if (!is_array($item) && !is_object($item)) {
                $object->{$key} = $item;
            } elseif (isset(self::SCHEMA_DATA_KEYWORDS[$key])) {
                $object->{$key} = self::convert($item);
            } elseif (!isset(self::SCHEMA_MAP_KEYWORDS[$key])) {
                $object->{$key} = self::convertSchema($item);
            } elseif ($item instanceof stdClass) {
                $object->{$key} = array_values(get_object_vars($item)) ?: new stdClass();
            } else {
                $object->{$key} = (object) array_map(self::convertSchema(...), $item);
            }
        }

        return $object;
    }

    /**
     * Whether `$values` holds `$value` as JSON (JSON Schema equality: objects
     * by members, `1` equals `1.0`), whatever PHP shape carries them. Two
     * `{}` are one value however many objects carry them.
     *
     * @param array<mixed> $values
     */
    public static function jsonContains(array $values, mixed $value): bool
    {
        $value = self::convert($value);
        foreach ($values as $candidate) {
            if (Helper::equals(self::convert($candidate), $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$value` for code that only reads it: `$value` itself when
     * {@see self::convert()} would change nothing but object identity, else
     * the converted copy. Decided from the value, never from where it came
     * from, so a mixed PHP graph is still converted. The result may be the
     * caller's own objects: never write to it (issue #1009).
     */
    public static function forReading(mixed $value): mixed
    {
        // An associative root, the usual legacy body, is settled without the walk.
        if (is_array($value) && !array_is_list($value)) {
            return self::convert($value);
        }

        return self::isNormalized($value) ? $value : self::convert($value);
    }

    /**
     * Whether convert() would only copy: every array is a list and every
     * stdClass is exactly that class. Other objects pass through it as is.
     */
    private static function isNormalized(mixed $value): bool
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                return false;
            }
        } elseif (!$value instanceof stdClass) {
            return true;
        } elseif ($value::class !== stdClass::class) {
            // convert() keeps only a subclass' public properties.
            return false;
        }

        foreach ($value as $item) {
            if ((is_array($item) || is_object($item)) && !self::isNormalized($item)) {
                return false;
            }
        }

        return true;
    }
}
