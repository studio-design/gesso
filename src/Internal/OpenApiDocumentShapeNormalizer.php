<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use stdClass;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Validation\Support\ObjectConverter;

use function array_is_list;
use function array_key_last;
use function count;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_string;

/**
 * Restores PHP's historical array representation after parsing object maps,
 * while retaining empty Security Requirement Objects and declared values
 * (`example`, `examples`, `default`, `const`, `enum` items). Those are literal
 * JSON: normalizing their `{}` to `[]` changes the payload scaffolding sends
 * and the value a schema compares against.
 *
 * This must run after reference resolution. An external document may contain
 * only a Schema Object, so its decoder cannot know whether a key named
 * `security` is an Operation Object field or a user-defined schema property.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class OpenApiDocumentShapeNormalizer
{
    /**
     * Named maps the running normalization has finished, as [input, output]
     * by entry count and last key. The resolver shares one array between the
     * reference sites of a schema, and `===` returns at once for the same
     * array, so the map is walked once and its normalized copy stays shared
     * (issue #1019). Emptied when the call ends.
     *
     * @var array<int, array<array-key, array{0: array<array-key, mixed>, 1: array<array-key, mixed>}>>
     */
    private static array $namedMaps = [];

    private function __construct() {}

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    public static function normalizeResolvedDocument(array $document): array
    {
        $normalized = [];

        try {
            foreach ($document as $key => $value) {
                $normalized[$key] = match ($key) {
                    'security' => self::normalizeSecurityRequirements($value),
                    'paths', 'webhooks' => self::normalizePathItemMap($value),
                    'components' => self::normalizeComponents($value),
                    default => self::normalizeGeneric($value, $key),
                };
            }
        } finally {
            self::$namedMaps = [];
        }

        return $normalized;
    }

    /**
     * A schema the document holds behind a {@see RecursiveSchema}, which the
     * walk above stops at.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    public static function normalizeSchema(array $schema): array
    {
        try {
            /** @var array<array-key, mixed> */
            return self::normalizeGeneric($schema);
        } finally {
            self::$namedMaps = [];
        }
    }

    private static function normalizeComponents(mixed $components): mixed
    {
        if (!is_array($components)) {
            return self::normalizeGeneric($components);
        }

        $normalized = [];
        foreach ($components as $key => $value) {
            $normalized[$key] = match ($key) {
                'pathItems' => self::normalizePathItemMap($value),
                'callbacks' => self::normalizeCallbackMap($value),
                'requestBodies', 'responses' => self::normalizeBodyMap($value),
                'examples' => self::normalizeExamples($value),
                default => self::normalizeGeneric($value, $key),
            };
        }

        return $normalized;
    }

    private static function normalizePathItemMap(mixed $pathItems): mixed
    {
        if (!is_array($pathItems)) {
            return self::normalizeGeneric($pathItems);
        }

        $normalized = [];
        foreach ($pathItems as $name => $pathItem) {
            $normalized[$name] = is_array($pathItem)
                ? self::normalizePathItem($pathItem)
                : self::normalizeGeneric($pathItem);
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $pathItem
     *
     * @return array<int|string, mixed>
     */
    private static function normalizePathItem(array $pathItem): array
    {
        $normalized = [];

        foreach ($pathItem as $key => $value) {
            if (is_string($key) && in_array($key, OpenApiOperationResolver::FIXED_OPERATION_FIELDS, true)) {
                $normalized[$key] = is_array($value)
                    ? self::normalizeOperation($value)
                    : self::normalizeGeneric($value);

                continue;
            }

            $normalized[$key] = $key === 'additionalOperations'
                ? self::normalizeOperationMap($value)
                : self::normalizeGeneric($value, $key);
        }

        return $normalized;
    }

    private static function normalizeOperationMap(mixed $operations): mixed
    {
        if (!is_array($operations)) {
            return self::normalizeGeneric($operations);
        }

        $normalized = [];
        foreach ($operations as $method => $operation) {
            $normalized[$method] = is_array($operation)
                ? self::normalizeOperation($operation)
                : self::normalizeGeneric($operation);
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $operation
     *
     * @return array<int|string, mixed>
     */
    private static function normalizeOperation(array $operation): array
    {
        $normalized = [];

        foreach ($operation as $key => $value) {
            $normalized[$key] = match ($key) {
                'security' => self::normalizeSecurityRequirements($value),
                'callbacks' => self::normalizeCallbackMap($value),
                'requestBody' => self::normalizeBody($value),
                'responses' => self::normalizeBodyMap($value),
                default => self::normalizeGeneric($value, $key),
            };
        }

        return $normalized;
    }

    private static function normalizeCallbackMap(mixed $callbacks): mixed
    {
        if (!is_array($callbacks)) {
            return self::normalizeGeneric($callbacks);
        }

        $normalized = [];
        foreach ($callbacks as $name => $callback) {
            $normalized[$name] = self::normalizeCallback($callback);
        }

        return $normalized;
    }

    private static function normalizeBodyMap(mixed $bodies): mixed
    {
        if (!is_array($bodies)) {
            return self::normalizeGeneric($bodies);
        }
        foreach ($bodies as $key => $body) {
            $bodies[$key] = self::normalizeBody($body);
        }

        return $bodies;
    }

    private static function normalizeBody(mixed $body): mixed
    {
        if (!is_array($body)) {
            return self::normalizeGeneric($body);
        }
        foreach ($body as $key => $value) {
            if ($key !== 'content' || !is_array($value)) {
                // SpecDocumentDecoder tags a malformed `links: […]` as a non-empty object; `{}` is an empty Links map.
                $body[$key] = $key === 'links' && $value instanceof stdClass && !self::isEmptyObject($value) ? $value : self::normalizeGeneric($value, $key);

                continue;
            }
            foreach ($value as $type => $media) {
                if (!is_array($media)) {
                    $value[$type] = self::normalizeGeneric($media);

                    continue;
                }
                foreach ($media as $field => $node) {
                    $media[$field] = match ($field) {
                        'example' => $node,
                        'examples' => self::normalizeExamples($node),
                        default => self::normalizeGeneric($node, $field),
                    };
                }
                $value[$type] = $media;
            }
            $body[$key] = $value;
        }

        return $body;
    }

    private static function normalizeExamples(mixed $examples): mixed
    {
        if (!is_array($examples)) {
            return self::normalizeGeneric($examples);
        }
        foreach ($examples as $name => $example) {
            if (!is_array($example)) {
                $examples[$name] = self::normalizeGeneric($example);

                continue;
            }
            foreach ($example as $key => $value) {
                $example[$key] = $key === 'value' ? $value : self::normalizeGeneric($value);
            }
            $examples[$name] = $example;
        }

        return $examples;
    }

    private static function normalizeCallback(mixed $callback): mixed
    {
        if (!is_array($callback)) {
            return self::normalizeGeneric($callback);
        }

        $normalized = [];
        foreach ($callback as $expression => $pathItem) {
            $normalized[$expression] = is_array($pathItem)
                ? self::normalizePathItem($pathItem)
                : self::normalizeGeneric($pathItem);
        }

        return $normalized;
    }

    private static function normalizeSecurityRequirements(mixed $requirements): mixed
    {
        // Preserve an empty object at the field boundary. Only an empty object
        // *inside* a valid security list means anonymous access; `security: {}`
        // is a malformed container and must reach SecurityValidator as an
        // object so its list-shape guard can reject it.
        if (self::isEmptyObject($requirements)) {
            return $requirements;
        }

        if (!is_array($requirements)) {
            return self::normalizeGeneric($requirements);
        }

        $normalized = [];
        foreach ($requirements as $key => $requirement) {
            $normalized[$key] = self::isEmptyObject($requirement)
                ? $requirement
                : self::normalizeGeneric($requirement);
        }

        return $normalized;
    }

    /**
     * @param null|int|string $key the key `$value` sits under. Below a
     *                             user-named map (`properties`, `schemas`, …)
     *                             keys are names, not keywords.
     */
    private static function normalizeGeneric(mixed $value, null|int|string $key = null): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (!is_array($value)) {
            return $value;
        }

        // `encoding` (property names) and server `variables` are named maps too.
        if (in_array($key, [...OpenApiRefResolver::USER_NAMED_MAP_KEYS, 'encoding', 'variables'], true)) {
            return self::normalizeNamedMap($value);
        }

        // Write only the children that change so untouched subtrees keep
        // sharing their zvals (copy-on-write) with the resolver output.
        foreach ($value as $childKey => $child) {
            if (!is_array($child) && !$child instanceof stdClass) {
                continue;
            }
            // Declared values (`const: {}`, `example: [{}]`, …) keep their
            // JSON types: the decoder left their `{}` an object. The
            // resolver's origin marker holds only strings and null.
            if (
                $childKey === OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION ||
                in_array($childKey, SpecDocumentDecoder::DATA_KEYS, true) ||
                ($childKey === 'enum' && is_array($child) && array_is_list($child)) ||
                // SpecDocumentDecoder tags a list here as a non-empty object.
                (isset(ObjectConverter::SCHEMA_MAP_KEYWORDS[$childKey]) && $child instanceof stdClass && !self::isEmptyObject($child))
            ) {
                continue;
            }
            $normalizedChild = self::normalizeGeneric($child, $childKey);
            if ($normalizedChild !== $child || $child instanceof stdClass) {
                $value[$childKey] = $normalizedChild;
            }
        }

        return $value;
    }

    /**
     * The keys are names, so every child is normalized without one.
     *
     * @param array<array-key, mixed> $map
     *
     * @return array<array-key, mixed>
     */
    private static function normalizeNamedMap(array $map): array
    {
        $count = count($map);
        // Looking up a smaller map costs about as much as walking it.
        $memoize = $count >= 4;
        if ($memoize) {
            // Count and last key only find a candidate; `===` decides. One
            // entry per pair: different maps that share both and alternate
            // are each walked again.
            $last = array_key_last($map);
            $seen = self::$namedMaps[$count][$last] ?? null;
            if ($seen !== null && $seen[0] === $map) {
                return $seen[1];
            }
        }

        $normalized = $map;
        foreach ($map as $name => $child) {
            if (!is_array($child) && !$child instanceof stdClass) {
                continue;
            }
            $normalizedChild = self::normalizeGeneric($child);
            if ($normalizedChild !== $child || $child instanceof stdClass) {
                $normalized[$name] = $normalizedChild;
            }
        }
        if ($memoize) {
            self::$namedMaps[$count][$last] = [$map, $normalized];
        }

        return $normalized;
    }

    private static function isEmptyObject(mixed $value): bool
    {
        return $value instanceof stdClass && get_object_vars($value) === [];
    }
}
