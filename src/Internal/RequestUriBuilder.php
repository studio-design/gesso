<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Studio\Gesso\Validation\Support\ParameterStyleSerializer;

use function array_filter;
use function array_map;
use function implode;
use function is_array;
use function is_bool;
use function str_replace;

/**
 * Request-target building for explored cases: `{name}` path templates and
 * query strings, each value written in its declared style
 * ({@see ParameterStyleSerializer}), and the boolean spelling
 * (`true` / `false`) used on the wire.
 *
 * @internal Request plumbing for ExploredCase; not public API.
 */
final class RequestUriBuilder
{
    private function __construct() {}

    /**
     * @param array<string, mixed> $pathParams
     * @param array<string, mixed> $query
     * @param list<array<string, mixed>> $parameters the operation's parameter declarations
     */
    public static function build(string $template, array $pathParams, array $query, string $prefix, array $parameters): string
    {
        $queryString = self::query($query, $parameters);

        return $prefix . self::path($template, $pathParams, $parameters) . ($queryString === null ? '' : '?' . $queryString);
    }

    public static function serialise(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_array($value) ? array_map(self::serialise(...), $value) : $value;
    }

    /**
     * @param array<string, mixed> $pathParams
     * @param list<array<string, mixed>> $parameters the operation's parameter declarations
     */
    private static function path(string $template, array $pathParams, array $parameters): string
    {
        foreach ($pathParams as $name => $value) {
            $segment = ParameterStyleSerializer::serialize($value, ParameterStyleSerializer::declaration($parameters, 'path', (string) $name));
            $template = str_replace('{' . $name . '}', (string) $segment, $template);
        }

        return $template;
    }

    /**
     * @param array<string, mixed> $query
     * @param list<array<string, mixed>> $parameters the operation's parameter declarations
     */
    private static function query(array $query, array $parameters): ?string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = ParameterStyleSerializer::serialize($value, ParameterStyleSerializer::declaration($parameters, 'query', (string) $name));
        }
        $pairs = array_filter($pairs, static fn(?string $pair): bool => $pair !== null);

        return $pairs === [] ? null : implode('&', $pairs);
    }
}
