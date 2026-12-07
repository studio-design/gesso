<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use Opis\JsonSchema\Helper;
use stdClass;

use function array_is_list;
use function array_map;
use function get_object_vars;
use function is_array;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ObjectConverter
{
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
     * stdClass in `$value`: opis writes `default` values into the objects it
     * validates, and that must not reach the caller's body (issue #860).
     */
    public static function convert(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            // Public properties only: what json_encode() would see.
            $value = get_object_vars($value);
        } elseif (!is_array($value)) {
            return $value;
        } elseif ($value === [] || array_is_list($value)) {
            // A new list, so an element held by reference is never written through.
            return array_map(self::convert(...), $value);
        }

        $object = new stdClass();
        foreach ($value as $key => $item) {
            $object->{$key} = self::convert($item);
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
}
