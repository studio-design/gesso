<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use JsonSerializable;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;

use function array_filter;
use function array_pop;
use function array_push;
use function array_search;
use function array_slice;
use function array_values;
use function explode;
use function implode;
use function is_array;
use function ltrim;
use function preg_replace;
use function rawurldecode;
use function sprintf;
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
    /** @var array<array-key, mixed> */
    private array $schema = [];

    /** @param string $name unique in the document, safe in a JSON Pointer without escaping */
    private function __construct(public readonly string $name, public readonly string $ref) {}

    /**
     * @param bool $followed false below an `x-` field, where nothing follows the reference and it needs no name
     * @param array<string, true> $names those taken in the document
     */
    public static function at(string $file, string $pointer, bool $followed, array &$names): self
    {
        $name = '';
        if ($followed) {
            // A failure shows it: no query of a URL.
            $base = self::definitionName($pointer === '' ? '/' . explode('?', $file)[0] : $pointer);
            for ($name = $base, $i = 2; isset($names[$name]); $i++) {
                $name = $base . '_' . $i;
            }
            $names[$name] = true;
        }

        return new self($name, $file . '#' . $pointer);
    }

    /**
     * The schema a node stands for: the node itself, or one level of the
     * definition when it is a recursive reference, merged with the keywords
     * beside it as the resolver merges those of any other `$ref`. A definition
     * may only name another one; a circle of those stays a reference, until
     * the resolver refuses it.
     *
     * @param array<array-key, mixed> $schema
     * @param null|string $dialect what the keywords beside it are read under; null when unknown, which keeps a definition that declares one apart
     * @param array<string, true> $named the definitions that led here, by `$ref`
     *
     * @return array<array-key, mixed>
     */
    public static function unfold(array $schema, ?string $dialect = null, array $named = []): array
    {
        $recursive = $schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION] ?? null;
        if ($recursive !== null && !$recursive instanceof self) {
            // The document brought the key along. Readers would unfold it forever.
            unset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION]);

            return $schema;
        }
        if ($recursive === null || isset($named[$recursive->ref])) {
            return $schema;
        }

        unset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION], $schema['$ref'], $schema[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION], $schema[OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION]);

        $definition = self::unfold($recursive->schema, $dialect, $named + [$recursive->ref => true]);

        return $schema === [] ? $definition : OpenApiRefResolver::mergeRefSiblings($definition, $schema, $dialect);
    }

    /**
     * The `$ref` of the first recursive reference anywhere in a resolved schema.
     *
     * @param array<array-key, mixed> $schema
     */
    public static function in(array $schema): ?string
    {
        // array_walk_recursive takes its input by reference and separates
        // shared subtrees, even when the callback only reads them.
        foreach ($schema as $value) {
            if ($value instanceof self) {
                return $value->ref;
            }
            if (is_array($value) && ($ref = self::in($value)) !== null) {
                return $ref;
            }
        }

        return null;
    }

    /** The last segment of a pointer, without a character a JSON Pointer or a URI fragment would escape. */
    public static function definitionName(string $pointer): string
    {
        $segment = OpenApiRefResolver::unescapePointerSegment(rawurldecode(ltrim((string) strrchr($pointer, '/'), '/')));

        return preg_replace('/[^A-Za-z0-9._-]+/', '_', $segment) ?: 'schema';
    }

    /** @return array<string, mixed> the node that stands for this schema where it leads back to itself */
    public function reference(): array
    {
        return ['$ref' => $this->ref, OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION => $this->name === '' ? null : $this];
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

    /**
     * Reject a schema that applies itself to the same value (`A: {allOf: [A]}`,
     * `A: {$ref: B}` with `B: {$ref: A}`): no value can ever be judged by it.
     * One depth-first search over the keywords that stay on the value, so each
     * schema is read once.
     *
     * @param array<string, bool> $checked by name: false while on the path, true once cleared
     * @param list<string> $path
     */
    public function assertReachesAnotherValue(array &$checked, array $path = []): void
    {
        if (isset($checked[$this->name])) {
            return;
        }
        $checked[$this->name] = false;
        $path[] = $this->ref;
        $nodes = [$this->schema];
        while ($nodes !== []) {
            $node = array_pop($nodes);
            $next = $node[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION] ?? null;
            if ($next instanceof self) {
                if (($checked[$next->name] ?? null) === false) {
                    throw new InvalidOpenApiSpecException(
                        InvalidOpenApiSpecReason::CircularRef,
                        sprintf(
                            'Circular $ref detected: %s. Each schema applies the next one to the same value, so no value can be checked. A recursive schema must reach itself through a property, an array item or another nested value.',
                            implode(' -> ', [...array_slice($path, (int) array_search($next->ref, $path, true)), $next->ref]),
                        ),
                        ref: $next->ref,
                    );
                }
                $next->assertReachesAnotherValue($checked, $path);
            }
            foreach ($node as $key => $child) {
                if (!is_array($child)) {
                    continue;
                }
                $children = match ($key) {
                    'allOf', 'anyOf', 'oneOf', 'dependentSchemas', 'dependencies' => $child,
                    'not', 'if', 'then', 'else' => [$child],
                    default => [],
                };
                array_push($nodes, ...array_values(array_filter($children, is_array(...))));
            }
        }
        $checked[$this->name] = true;
    }

    public function jsonSerialize(): string
    {
        return $this->ref;
    }
}
