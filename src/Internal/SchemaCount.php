<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;

use stdClass;
use Studio\Gesso\Spec\OpenApiRefResolver;

use function explode;
use function floor;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function ltrim;
use function preg_replace_callback;
use function rtrim;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * JSON Schema size bounds are mathematical integers. Both the resolver
 * (before folding two bounds) and opis (after conversion) need native ints.
 *
 * @internal Not part of the package's public API.
 */
final class SchemaCount
{
    public const KEYWORDS = ['minLength', 'maxLength', 'minItems', 'maxItems', 'minProperties', 'maxProperties'];

    private function __construct() {}

    public static function normalize(mixed $count): mixed
    {
        // This exclusive bound is exact on both 32- and 64-bit PHP, even
        // when casting PHP_INT_MAX to float rounds it up to 2^63.
        if (is_float($count) && $count >= 0 && $count < (float) PHP_INT_MAX + 1.0 && floor($count) === $count) {
            return (int) $count;
        }

        return $count;
    }

    /**
     * A parallel lookup only for documents where float rounding can change
     * a count. The source has already passed json_decode. Match an ordinary
     * count name or the suffix from its last Unicode escape. An unescaped
     * closing quote cannot occur inside a string. Decode the corrected copy
     * only on loss, so duplicate keys, arrays and escaped names line up.
     */
    public static function restoreJsonPrecision(string $json, mixed $decoded): void
    {
        // Up to 15 decimal digits round trip through a double. An exponent
        // can also move a short mantissa out of range or underflow to zero.
        $name = 'm(?:in|ax)(?:Length|Items|Properties)';
        if (str_contains($json, '\\u00')) {
            $name = '(?:' . $name . '|\\\\u00[\da-fA-F]{2}[a-zA-Z]*+)';
        }
        $corrected = preg_replace_callback(
            '~' . $name . '"\s*+:\s*+\K-?(?=[0-9.]{16}|[0-9.]++[eE])[0-9]++[.eE][0-9.eE+-]++~',
            static function (array $match): string {
                $number = $match[0];
                $float = (float) $number;
                if (!is_finite($float) || $float < 0 || floor($float) !== $float) {
                    return $number;
                }

                $exact = self::fromJsonNumber($number);
                if ($exact === self::normalize($float)) {
                    return $number;
                }

                return is_int($exact) ? (string) $exact : '"' . $number . '"';
            },
            $json,
        );
        if ($corrected !== null && $corrected !== $json) {
            self::restoreCounts($decoded, json_decode($corrected, true, 512, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Apply corrections to parsed objects before conversion to arrays so
     * the temporary lookup never coexists with the normalised document.
     */
    private static function restoreCounts(mixed $node, mixed $corrected, bool $named = false): void
    {
        if (!$node instanceof stdClass && !is_array($node)) {
            return;
        }

        foreach ($node as $key => $child) {
            if (!$named && is_string($key)) {
                if (is_float($child) && $node instanceof stdClass && in_array($key, self::KEYWORDS, true)) {
                    $node->{$key} = $corrected[$key];
                    continue;
                }

                if ($key === 'enum' || in_array($key, SpecDocumentDecoder::DATA_KEYS, true) || str_starts_with($key, 'x-')) {
                    continue;
                }
            }

            if (is_array($child) || $child instanceof stdClass) {
                self::restoreCounts($child, $corrected[$key], !$named && in_array($key, OpenApiRefResolver::USER_NAMED_MAP_KEYS, true));
            }
        }
    }

    /**
     * A decimal rounded to an integer by json_decode may have been a
     * fraction, or a different integer. Shift the decimal point in base
     * ten. Keep an invalid token as text so opis still rejects the schema.
     */
    private static function fromJsonNumber(string $number): int|string
    {
        [$mantissa, $exponent] = explode('e', strtolower($number)) + [1 => '0'];
        [$whole, $fraction] = explode('.', $mantissa) + [1 => ''];
        $digits = ltrim($whole . $fraction, '-0');
        if ($digits === '') {
            return 0;
        }
        if ($number[0] === '-') {
            return $number;
        }

        $width = strlen((string) PHP_INT_MAX);
        // Check both bounds before arithmetic to avoid overflowing on a
        // very long exponent or allocating a string of that length.
        $power = (int) $exponent;
        if ($power < -strlen($digits) || $power > $width + strlen($fraction)) {
            return $number;
        }
        $shift = $power - strlen($fraction);
        if ($shift < 0) {
            if (strlen(rtrim($digits, '0')) > strlen($digits) + $shift) {
                return $number;
            }

            $digits = substr($digits, 0, $shift);
        } elseif (strlen($digits) + $shift <= $width) {
            $digits .= str_repeat('0', $shift);
        } else {
            return $number;
        }

        $integer = (int) $digits;

        return (string) $integer === $digits ? $integer : $number;
    }
}
