<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Studio\Gesso\Validation\Support\ParameterStyleSerializer;

use function array_map;
use function implode;
use function is_array;
use function is_bool;
use function is_string;
use function str_replace;
use function strcasecmp;

/**
 * Request-target building for explored cases: `{name}` path templates and
 * query strings, each value written in its declared `style` / `explode`
 * ({@see ParameterStyleSerializer}). A name with no declaration in
 * `$parameters` is written as this class always has: `rawurlencode` for a
 * path segment, `http_build_query` for a query, with booleans spelled
 * `true` / `false`.
 *
 * @internal Request plumbing for ExploredCase; not public API.
 */
final class RequestUriBuilder
{
    private function __construct() {}

    /**
     * @param array<string, mixed> $pathParams
     * @param list<array<string, mixed>> $parameters the operation's Parameter Objects
     */
    public static function path(string $template, array $pathParams, array $parameters = []): string
    {
        foreach ($pathParams as $name => $value) {
            $name = (string) $name;
            $segment = ParameterStyleSerializer::pathSegment($name, $value, self::declaration($parameters, 'path', $name));
            $template = str_replace('{' . $name . '}', $segment ?? '', $template);
        }

        return $template;
    }

    /**
     * Each query parameter's encoded pairs, by name and in order.
     *
     * @param array<string, mixed> $query
     * @param list<array<string, mixed>> $parameters
     *
     * @return array<string, list<array{string, string}>>
     */
    public static function queryPairs(array $query, array $parameters = [], bool $php = true): array
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $name = (string) $name;
            $pairs[$name] = ParameterStyleSerializer::queryPairs($name, $value, self::declaration($parameters, 'query', $name), $php);
        }

        return $pairs;
    }

    /** @param array<string, list<array{string, string}>> $pairs {@see self::queryPairs()} */
    public static function joinPairs(array $pairs): string
    {
        $joined = [];
        foreach ($pairs as $named) {
            foreach ($named as [$key, $value]) {
                $joined[] = $key . '=' . $value;
            }
        }

        return implode('&', $joined);
    }

    /**
     * @param array<string, mixed> $pathParams
     * @param array<string, mixed> $query
     * @param list<array<string, mixed>> $parameters
     */
    public static function build(
        string $template,
        array $pathParams,
        array $query,
        string $prefix = '',
        array $parameters = [],
        bool $php = true,
    ): string {
        $uri = $prefix . self::path($template, $pathParams, $parameters);

        return $query === [] ? $uri : $uri . '?' . self::joinPairs(self::queryPairs($query, $parameters, $php));
    }

    /**
     * Header values in their `simple` style; a header that sends nothing is
     * left out.
     *
     * @param array<string, mixed> $headers
     * @param list<array<string, mixed>> $parameters
     *
     * @return array<string, string>
     */
    public static function headers(array $headers, array $parameters = []): array
    {
        $wire = [];
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $text = ParameterStyleSerializer::headerValue($value, self::declaration($parameters, 'header', $name));
            if ($text !== null) {
                $wire[$name] = $text;
            }
        }

        return $wire;
    }

    /**
     * The Parameter Object declaring `$name` in `$in` (header names compare
     * case-insensitively), or null.
     *
     * @param list<array<string, mixed>> $parameters
     *
     * @return null|array<string, mixed>
     */
    public static function declaration(array $parameters, string $in, string $name): ?array
    {
        foreach ($parameters as $parameter) {
            $declared = $parameter['name'] ?? null;
            if (($parameter['in'] ?? null) === $in && is_string($declared) && ($in === 'header' ? strcasecmp($declared, $name) === 0 : $declared === $name)) {
                return $parameter;
            }
        }

        return null;
    }

    public static function serialise(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_array($value) ? array_map(self::serialise(...), $value) : $value;
    }
}
