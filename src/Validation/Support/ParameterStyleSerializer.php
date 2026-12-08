<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

use Closure;
use stdClass;
use Studio\Gesso\Internal\RequestUriBuilder;

use function array_filter;
use function array_is_list;
use function array_map;
use function array_pad;
use function array_values;
use function explode;
use function get_object_vars;
use function http_build_query;
use function implode;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_scalar;
use function is_string;
use function json_encode;
use function rawurlencode;
use function str_ends_with;
use function str_replace;

/**
 * Writes a parameter value in its declared `style` / `explode` (OAS 3.2
 * §4.12.6 Style Examples), the inverse of {@see ParameterStyleDeserializer}.
 *
 * - Elements and keys are percent-encoded (RFC 3986) in query and path
 *   values, so a delimiter inside one (`a,b` → `a%2Cb`, a `label` `.` →
 *   `%2E`) stays data; headers are written as-is.
 * - `null`, `[]`, and `{}` children are not written, and a value that leaves
 *   nothing to write is not sent. {@see self::text()} keeps them, so a value
 *   that loses parts on the wire reads back different from its text.
 * - A nested value travels as JSON, except where PHP's bracket syntax spreads
 *   it (`$php`: exploded `form` and `deepObject`).
 * - An undeclared name (`$parameter === null`) or a style this class does not
 *   write is written as {@see RequestUriBuilder} always has: `http_build_query`
 *   for queries, `rawurlencode` for path segments.
 *
 * The writer does not throw for a declared parameter: whether a value
 * round-trips is for the caller to check by reading it back. The undeclared
 * fallback keeps {@see RequestUriBuilder}'s behaviour as it is, warnings and
 * errors for a non-scalar path value included.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ParameterStyleSerializer
{
    private function __construct() {}

    /**
     * The query pairs a parameter is sent as, percent-encoded and in order.
     * `$php` selects PHP's bracket syntax for exploded `form` arrays
     * (`tags[0]=a`, or `tags[]=a` repeated when the name ends in `[]`) and
     * for nested values; other rows are the same in both syntaxes.
     *
     * @param null|array<string, mixed> $parameter
     *
     * @return list<array{string, string}>
     */
    public static function queryPairs(string $name, mixed $value, ?array $parameter, bool $php): array
    {
        if ($parameter === null) {
            return self::legacyPairs($name, $value);
        }
        if (($parameter['style'] ?? null) === 'deepObject') {
            if ($php) {
                return self::legacyPairs($name, self::plain($value));
            }
            $style = null;
        } else {
            $style = ParameterStyle::of(['in' => 'query'] + $parameter);
            if ($style === null) {
                return self::legacyPairs($name, $value);
            }
        }

        $shape = self::shape($value);
        if ($shape === null) {
            return [];
        }
        [$kind, $payload] = $shape;
        $key = rawurlencode($name);
        if (is_string($payload)) {
            return [[$key, rawurlencode($payload)]];
        }

        if ($style === null) {
            $pairs = [];
            foreach ($payload as $property => $item) {
                $pairs[] = [rawurlencode("{$name}[{$property}]"), rawurlencode(self::piece($item))];
            }

            return $pairs;
        }

        if ($style->style === 'form' && $style->explode) {
            if ($kind === 'array') {
                if ($php && !str_ends_with($name, '[]')) {
                    return self::legacyPairs($name, self::plain($value));
                }

                return array_map(static fn(mixed $item): array => [$key, rawurlencode(self::piece($item))], $payload);
            }

            $pairs = [];
            foreach ($payload as $property => $item) {
                $property = (string) $property;
                if ($php && !is_scalar($item)) {
                    foreach (self::legacyPairs($property, self::plain($item)) as $pair) {
                        $pairs[] = $pair;
                    }
                } else {
                    $pairs[] = [rawurlencode($property), rawurlencode(self::piece($item))];
                }
            }

            return $pairs;
        }

        return [[$key, self::joined($style, $name, $kind, $payload, rawurlencode(...), true)]];
    }

    /**
     * A path parameter's segment in its `simple` / `label` / `matrix` style.
     * `null` when it is empty.
     *
     * @param null|array<string, mixed> $parameter
     */
    public static function pathSegment(string $name, mixed $value, ?array $parameter): ?string
    {
        $style = $parameter === null ? null : ParameterStyle::of(['in' => 'path'] + $parameter);
        if ($style === null) {
            $segment = rawurlencode((string) RequestUriBuilder::serialise($value));
        } else {
            $shape = self::shape($value);
            if ($shape === null) {
                return null;
            }
            // `.` is unreserved, so rawurlencode() leaves the `label` delimiter alone.
            $encode = $style->style === 'label'
                ? static fn(string $piece): string => str_replace('.', '%2E', rawurlencode($piece))
                : rawurlencode(...);
            $segment = self::joined($style, $name, $shape[0], $shape[1], $encode, false);
        }

        return $segment === '' ? null : $segment;
    }

    /**
     * A header's value in its `simple` style. Headers are not
     * percent-encoded (OAS 3.2 §4.12.2.2). `null` when nothing is sent.
     *
     * @param null|array<string, mixed> $parameter the Parameter or Header Object
     */
    public static function headerValue(mixed $value, ?array $parameter): ?string
    {
        $parameter ??= [];
        $style = ParameterStyle::of(['in' => 'header'] + $parameter) ?? ParameterStyle::of(['in' => 'header']);
        $shape = self::shape($value);
        if ($style === null || $shape === null) {
            return null;
        }
        $name = $parameter['name'] ?? '';

        return self::joined($style, is_string($name) ? $name : '', $shape[0], $shape[1], static fn(string $piece): string => $piece, false);
    }

    /**
     * The text a generated value is meant to arrive as: booleans as
     * `true` / `false`, numbers as strings, objects as maps. Unlike the
     * writer it keeps `null` and empty children and every element, so it
     * is the value to compare a read-back value against.
     */
    public static function text(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            return array_map(self::text(...), $value);
        }

        return is_scalar($value) ? self::scalar($value) : $value;
    }

    /**
     * The value's kind and its scalar text or the children that are written;
     * `null` when nothing is.
     *
     * @return null|array{'array'|'object', array<array-key, mixed>}|array{null, string}
     */
    private static function shape(mixed $value): ?array
    {
        if (!is_array($value) && !$value instanceof stdClass) {
            return $value === null ? null : [null, self::piece($value)];
        }

        $isList = is_array($value) && array_is_list($value);
        $children = array_filter(
            is_array($value) ? $value : get_object_vars($value),
            static fn(mixed $child): bool => $child !== null && $child !== [] && !($child instanceof stdClass && get_object_vars($child) === []),
        );
        if ($children === []) {
            return null;
        }

        return $isList ? ['array', array_values($children)] : ['object', $children];
    }

    /**
     * The RFC 6570-style value: prefix, then elements or key/value pieces
     * joined by the style's delimiter.
     *
     * @param null|'array'|'object' $kind
     * @param array<array-key, mixed>|string $payload
     * @param Closure(string): string $encode
     */
    private static function joined(ParameterStyle $style, string $name, ?string $kind, array|string $payload, Closure $encode, bool $inQuery): string
    {
        $prefix = $style->prefix($kind, $name);
        if ($style->style === 'matrix' && !($style->explode && $kind !== null)) {
            $prefix .= '=';
        }
        if (is_string($payload)) {
            // Style Examples: the empty string is `;color`, not `;color=`.
            return ($payload === '' && $style->style === 'matrix' ? $style->prefix(null, $name) : $prefix) . $encode($payload);
        }

        $delimiter = $style->delimiter($kind, $name);
        if ($inQuery && $delimiter !== ',') {
            // Style Examples: `blue%20black`, `blue%7Cblack`.
            $delimiter = rawurlencode($delimiter);
        }

        $pieces = [];
        foreach ($payload as $key => $item) {
            $item = $encode(self::piece($item));
            if ($kind === 'array') {
                $pieces[] = $item;
            } elseif ($style->explode) {
                $pieces[] = $encode((string) $key) . '=' . $item;
            } else {
                $pieces[] = $encode((string) $key);
                $pieces[] = $item;
            }
        }

        return $prefix . implode($delimiter, $pieces);
    }

    /** One element's text: a scalar, or JSON for a nested value. */
    private static function piece(mixed $value): string
    {
        return is_scalar($value)
            ? self::scalar($value)
            : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * A float is written with the shortest digits that read back as the same
     * float (`serialize_precision`), not `(string)`'s 14 (`1.000000000000001`
     * would become `1`).
     */
    private static function scalar(bool|float|int|string $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) && is_finite($value) => (string) json_encode($value),
            default => (string) $value,
        };
    }

    /**
     * Objects as arrays all the way down, so the bracket syntax spells their
     * booleans as {@see RequestUriBuilder::serialise()} does for arrays.
     */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }

    /**
     * {@see RequestUriBuilder::query()}'s output for one name, as pairs.
     *
     * @return list<array{string, string}>
     */
    private static function legacyPairs(string $name, mixed $value): array
    {
        $query = http_build_query([$name => RequestUriBuilder::serialise($value)], '', '&');
        if ($query === '') {
            return [];
        }

        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            [$key, $item] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[] = [$key, $item];
        }

        return $pairs;
    }
}
