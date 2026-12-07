<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use Opis\JsonSchema\Helper;
use stdClass;

use function array_is_list;
use function array_map;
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
     * become stdClass. Lists and empty arrays remain arrays. Non-array values
     * pass through unchanged.
     */
    public static function convert(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if ($value === [] || array_is_list($value)) {
            /** @var list<mixed> $value */
            foreach ($value as $i => $item) {
                $value[$i] = self::convert($item);
            }

            return $value;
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

    /**
     * {@see self::convert()}, but every object in the result is new, so
     * nothing done to the result reaches `$value` and the other way round.
     * opis writes `default` values into the objects it validates; a copy
     * taken before validation still holds only what the server sent.
     */
    public static function detachedCopy(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $copy = new stdClass();
            foreach ((array) $value as $key => $item) {
                $copy->{$key} = self::detachedCopy($item);
            }

            return $copy;
        }
        if (!is_array($value)) {
            return $value;
        }
        if ($value === [] || array_is_list($value)) {
            return array_map(self::detachedCopy(...), $value);
        }

        return self::detachedCopy((object) $value);
    }
}
