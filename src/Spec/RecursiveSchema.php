<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use JsonSerializable;

use function array_walk_recursive;
use function ltrim;
use function preg_replace;
use function rawurldecode;
use function strrchr;

/**
 * The target of a `$ref` that leads back to itself. The resolver inlines every
 * other `$ref`; here it leaves `{$ref, x-studio-gesso-recursive-schema: this}`,
 * and the object hands out the definition one level at a time. An array walker
 * stops at the object, so no walk over a resolved document can loop.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class RecursiveSchema implements JsonSerializable
{
    public const KEY = 'x-studio-gesso-recursive-schema';

    /** @var array<array-key, mixed> */
    private array $schema = [];

    /** @param string $name unique in the document, safe in a JSON Pointer without escaping */
    public function __construct(public readonly string $name, public readonly string $ref) {}

    /**
     * The schema a node stands for: the node itself, or one level of the
     * definition when it is a recursive reference, merged with the keywords
     * beside it as the resolver merges those of any other `$ref`. A definition
     * may only name another one; the resolver refuses a circle of those.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    public static function unfold(array $schema): array
    {
        $recursive = $schema[self::KEY] ?? null;
        if (!$recursive instanceof self) {
            return $schema;
        }

        unset($schema[self::KEY], $schema['$ref'], $schema[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION], $schema[OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION]);

        $definition = self::unfold($recursive->schema);

        return $schema === [] ? $definition : OpenApiRefResolver::mergeRefSiblings($definition, $schema, null);
    }

    /**
     * The `$ref` of the first recursive reference anywhere in a resolved schema.
     *
     * @param array<array-key, mixed> $schema
     */
    public static function in(array $schema): ?string
    {
        $ref = null;
        array_walk_recursive($schema, static function (mixed $value) use (&$ref): void {
            if ($value instanceof self) {
                $ref ??= $value->ref;
            }
        });

        return $ref;
    }

    /** The last segment of a pointer, without a character a JSON Pointer or a URI fragment would escape. */
    public static function definitionName(string $pointer): string
    {
        $segment = OpenApiRefResolver::unescapePointerSegment(rawurldecode(ltrim((string) strrchr($pointer, '/'), '/')));

        return preg_replace('/[^A-Za-z0-9._-]+/', '_', $segment) ?: 'schema';
    }

    /** @return array<array-key, mixed> the resolved definition, one level of it */
    public function schema(): array
    {
        return $this->schema;
    }

    /**
     * For the resolver, which knows the definition only once it has walked it.
     *
     * @param array<array-key, mixed> $schema
     */
    public function resolveTo(array $schema): void
    {
        $this->schema = $schema;
    }

    public function jsonSerialize(): string
    {
        return $this->ref;
    }
}
