<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use stdClass;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSchemaConverter;

use function array_is_list;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_bool;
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
    private function __construct(private readonly OpenApiVersion $version) {}

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    public static function normalizeResolvedDocument(array $document): array
    {
        // The loader verifies the version before resolution. Isolated
        // fragments without a version keep the object-only shape.
        $normalizer = new self(isset($document['openapi']) ? OpenApiVersion::fromSpec($document) : OpenApiVersion::V3_0);
        $normalized = [];

        foreach ($document as $key => $value) {
            $normalized[$key] = match ($key) {
                'security' => self::normalizeSecurityRequirements($value),
                'paths', 'webhooks' => $normalizer->normalizePathItemMap($value),
                'components' => $normalizer->normalizeComponents($value),
                default => self::normalizeGeneric($value, $key),
            };
        }

        return $normalized;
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
        $named = in_array($key, [...OpenApiRefResolver::USER_NAMED_MAP_KEYS, 'encoding', 'variables'], true);
        // Write only the children that change so untouched subtrees keep
        // sharing their zvals (copy-on-write) with the resolver output.
        foreach ($value as $childKey => $child) {
            if (!is_array($child) && !$child instanceof stdClass) {
                continue;
            }
            // Declared values (`const: {}`, `example: [{}]`, …) keep their
            // JSON types: the decoder left their `{}` an object.
            if (!$named && (in_array($childKey, SpecDocumentDecoder::DATA_KEYS, true) || ($childKey === 'enum' && is_array($child) && array_is_list($child)))) {
                continue;
            }
            $normalizedChild = self::normalizeGeneric($child, $named ? null : $childKey);
            if ($normalizedChild !== $child || $child instanceof stdClass) {
                $value[$childKey] = $normalizedChild;
            }
        }

        return $value;
    }

    private static function isEmptyObject(mixed $value): bool
    {
        return $value instanceof stdClass && get_object_vars($value) === [];
    }

    private function normalizeComponents(mixed $components): mixed
    {
        if (!is_array($components)) {
            return self::normalizeGeneric($components);
        }

        $normalized = [];
        foreach ($components as $key => $value) {
            $normalized[$key] = match ($key) {
                'pathItems' => $this->normalizePathItemMap($value),
                'callbacks' => $this->normalizeCallbackMap($value),
                'requestBodies', 'responses' => $this->normalizeBodyMap($value),
                'examples' => self::normalizeExamples($value),
                default => self::normalizeGeneric($value, $key),
            };
        }

        return $normalized;
    }

    private function normalizePathItemMap(mixed $pathItems): mixed
    {
        if (!is_array($pathItems)) {
            return self::normalizeGeneric($pathItems);
        }

        $normalized = [];
        foreach ($pathItems as $name => $pathItem) {
            $normalized[$name] = is_array($pathItem)
                ? $this->normalizePathItem($pathItem)
                : self::normalizeGeneric($pathItem);
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $pathItem
     *
     * @return array<int|string, mixed>
     */
    private function normalizePathItem(array $pathItem): array
    {
        $normalized = [];

        foreach ($pathItem as $key => $value) {
            if (is_string($key) && in_array($key, OpenApiOperationResolver::FIXED_OPERATION_FIELDS, true)) {
                $normalized[$key] = is_array($value)
                    ? $this->normalizeOperation($value)
                    : self::normalizeGeneric($value);

                continue;
            }

            $normalized[$key] = $key === 'additionalOperations'
                ? $this->normalizeOperationMap($value)
                : self::normalizeGeneric($value, $key);
        }

        return $normalized;
    }

    private function normalizeOperationMap(mixed $operations): mixed
    {
        if (!is_array($operations)) {
            return self::normalizeGeneric($operations);
        }

        $normalized = [];
        foreach ($operations as $method => $operation) {
            $normalized[$method] = is_array($operation)
                ? $this->normalizeOperation($operation)
                : self::normalizeGeneric($operation);
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $operation
     *
     * @return array<int|string, mixed>
     */
    private function normalizeOperation(array $operation): array
    {
        $normalized = [];

        foreach ($operation as $key => $value) {
            $normalized[$key] = match ($key) {
                'security' => self::normalizeSecurityRequirements($value),
                'callbacks' => $this->normalizeCallbackMap($value),
                'requestBody' => $this->normalizeBody($value),
                'responses' => $this->normalizeBodyMap($value),
                default => self::normalizeGeneric($value, $key),
            };
        }

        return $normalized;
    }

    private function normalizeCallbackMap(mixed $callbacks): mixed
    {
        if (!is_array($callbacks)) {
            return self::normalizeGeneric($callbacks);
        }

        $normalized = [];
        foreach ($callbacks as $name => $callback) {
            $normalized[$name] = $this->normalizeCallback($callback);
        }

        return $normalized;
    }

    private function normalizeBodyMap(mixed $bodies): mixed
    {
        if (!is_array($bodies)) {
            return self::normalizeGeneric($bodies);
        }
        foreach ($bodies as $key => $body) {
            $bodies[$key] = $this->normalizeBody($body);
        }

        return $bodies;
    }

    private function normalizeBody(mixed $body): mixed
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
                    // Only the Media Type's schema slots may be booleans.
                    // Keep opaque examples and malformed containers intact.
                    if (is_bool($node) && (
                        ($field === 'schema' && $this->version !== OpenApiVersion::V3_0) ||
                        ($field === 'itemSchema' && $this->version === OpenApiVersion::V3_2)
                    )) {
                        $media[$field] = OpenApiSchemaConverter::booleanSchema($node);

                        continue;
                    }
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

    private function normalizeCallback(mixed $callback): mixed
    {
        if (!is_array($callback)) {
            return self::normalizeGeneric($callback);
        }

        $normalized = [];
        foreach ($callback as $expression => $pathItem) {
            $normalized[$expression] = is_array($pathItem)
                ? $this->normalizePathItem($pathItem)
                : self::normalizeGeneric($pathItem);
        }

        return $normalized;
    }
}
