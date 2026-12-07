<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;

use function array_filter;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function get_object_vars;
use function implode;
use function is_array;
use function is_bool;
use function is_object;
use function is_string;
use function json_encode;
use function rawurlencode;
use function str_replace;
use function strcasecmp;

/**
 * The inverse of {@see ParameterStyleDeserializer}: writes a path, header, or
 * query value in its declared `style` / `explode` as the OAS 3.2 Style
 * Examples table (§4.12.6) spells it, with the same location defaults
 * ({@see ParameterStyleDeserializer::serialization()}) and prefixes.
 *
 * Path and query pieces are percent-encoded one by one, so a delimiter inside
 * a value (`%2C`, and `%2E` under `label`) stays data while the joining one
 * stays literal — the deserializer splits before decoding. Headers are not
 * percent-encoded (§4.12.2.2). Nulls, and the empty lists and objects a query
 * string or header cannot carry, send nothing. A nested value, which no style
 * defines, goes out as JSON.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ParameterStyleSerializer
{
    private const QUERY_DELIMITERS = ['form' => ',', 'pipeDelimited' => '%7C', 'spaceDelimited' => '%20'];

    private function __construct() {}

    /**
     * The declaration for `$name` in `$in` (header names case-insensitively),
     * or a bare one that takes the location defaults.
     *
     * @param list<array<string, mixed>> $parameters
     *
     * @return array<string, mixed>
     */
    public static function declaration(array $parameters, string $in, string $name): array
    {
        foreach ($parameters as $parameter) {
            $declared = $parameter['name'] ?? null;
            if (($parameter['in'] ?? null) === $in && is_string($declared) && ($in === 'header' ? strcasecmp($declared, $name) === 0 : $declared === $name)) {
                return $parameter;
            }
        }

        return ['in' => $in, 'name' => $name];
    }

    /**
     * A path segment or header value, or for a query parameter its
     * `name=value` pairs; `null` when the value sends nothing.
     *
     * @param array<string, mixed> $parameter
     */
    public static function serialize(mixed $value, array $parameter): ?string
    {
        $in = $parameter['in'] ?? 'query';
        $name = is_string($parameter['name'] ?? null) ? $parameter['name'] : '';
        [$style, $explode] = ($parameter['style'] ?? null) === 'deepObject'
            ? ['deepObject', true]
            : ParameterStyleDeserializer::serialization($parameter) ?? ParameterStyleDeserializer::serialization(['in' => $in]) ?? ['form', true];

        $value = self::withoutNulls($value);
        $kind = is_array($value) ? (array_is_list($value) ? 'array' : 'object') : null;
        if ($in !== 'path' && ($value === null || $value === [])) {
            return null;
        }

        if ($in === 'header') {
            return implode(',', self::pieces($value, $explode, static fn(string $piece): string => $piece));
        }

        $encode = $style === 'label'
            ? static fn(string $piece): string => str_replace('.', '%2E', rawurlencode($piece))
            : rawurlencode(...);
        $pieces = self::pieces($value, $explode, $encode);

        if ($in === 'path') {
            $prefix = ParameterStyleDeserializer::prefix($style, $explode, $kind, $name);

            return match (true) {
                $style === 'label' => $prefix . implode($explode ? '.' : ',', $pieces),
                $style === 'matrix' && $explode && $kind !== null => $prefix . implode($kind === 'object' ? ';' : ";{$name}=", $pieces),
                $style === 'matrix' => $prefix . ($pieces === [''] || $pieces === [] ? '' : '=' . implode(',', $pieces)),
                default => implode(',', $pieces),
            };
        }

        $encodedName = rawurlencode($name);
        if ($style === 'deepObject' && $kind === 'object') {
            return implode('&', array_map(
                static fn(int|string $key): string => rawurlencode("{$name}[{$key}]") . '=' . rawurlencode(self::text($value[$key])),
                array_keys($value),
            ));
        }
        if ($kind === null || !$explode) {
            return $encodedName . '=' . implode(self::QUERY_DELIMITERS[$style] ?? ',', $pieces);
        }

        // Exploded: the pieces travel as pairs of their own.
        return implode('&', $kind === 'object' ? $pieces : array_map(static fn(string $piece): string => "{$encodedName}={$piece}", $pieces));
    }

    /**
     * One piece for a primitive, the elements for an array, and for an object
     * `key=value` pairs (exploded) or alternating keys and values.
     *
     * @param callable(string): string $encode
     *
     * @return list<string>
     */
    private static function pieces(mixed $value, bool $explode, callable $encode): array
    {
        if (!is_array($value)) {
            return [$encode(self::text($value))];
        }
        if (array_is_list($value)) {
            return array_map(static fn(mixed $item): string => $encode(self::text($item)), $value);
        }

        $pieces = [];
        foreach ($value as $key => $item) {
            $pair = [$encode((string) $key), $encode(self::text($item))];
            $pieces = array_merge($pieces, $explode ? [implode('=', $pair)] : $pair);
        }

        return $pieces;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value), is_object($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            default => (string) $value,
        };
    }

    /** Objects as arrays, with null members dropped (a list stays a list). */
    private static function withoutNulls(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
            if ($value === []) {
                return [];
            }
            $isList = false;
        } elseif (is_array($value)) {
            $isList = array_is_list($value);
        } else {
            return $value;
        }

        $value = array_filter($value, static fn(mixed $item): bool => $item !== null);

        return $isList ? array_values($value) : $value;
    }
}
