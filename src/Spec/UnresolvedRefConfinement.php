<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use Studio\Gesso\Exception\InvalidOpenApiSpecException;

use function array_key_last;
use function count;
use function in_array;
use function is_array;
use function spl_object_id;
use function str_starts_with;

/**
 * Confines the unresolved references of a resolved document to the operations
 * that reach them: each such operation becomes an {@see UnresolvedRef}. Runs
 * once per load, and only for a document that has one.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class UnresolvedRefConfinement
{
    /** The resolver leaves `[MARK => UnresolvedRef]` at the site, because it handles targets as arrays. */
    public const MARK = 'x-studio-gesso-unresolved-ref';

    /** @var array<int, UnresolvedRef> by object id of the recursive schema that reaches it */
    private array $recursive = [];

    /**
     * Finished arrays as [input, output, reference], by entry count and last
     * key. The resolver shares one array between the reference sites of a
     * target, so without this a shared schema is walked once per site.
     *
     * @var array<int, array<array-key, array{array<array-key, mixed>, mixed, ?UnresolvedRef}>>
     */
    private array $memo = [];

    private function __construct() {}

    /**
     * @param array<string, mixed> $spec
     * @param array<array-key, RecursiveSchema> $recursive every recursive schema of the document
     * @param non-empty-list<UnresolvedRef> $refs
     *
     * @return array<string, mixed>
     *
     * @throws InvalidOpenApiSpecException when every operation depends on one of them
     */
    public static function confine(array $spec, array $recursive, array $refs): array
    {
        if (isset($spec[self::MARK])) {
            throw $refs[0]->exception();
        }
        $run = new self();
        $run->recursiveSchemas($recursive);
        foreach ($spec as $key => $value) {
            if (str_starts_with((string) $key, 'x-')) {
                continue;
            }
            if (is_array($value) && ($key === 'paths' || $key === 'webhooks')) {
                $spec[$key] = $run->pathItems($value);

                continue;
            }
            [$sealed, $ref] = $run->seal($value);
            // Every operation depends on these. The rest of the root is not
            // read, and a part of `components` only by what refers to it.
            if ($ref !== null && (in_array($key, ['servers', 'security'], true) || ($key === 'components' && $sealed === $ref))) {
                throw $ref->exception();
            }
            if ($key === 'components' && is_array($sealed) && is_array($value)) {
                if (is_array($value['pathItems'] ?? null)) {
                    $sealed['pathItems'] = $run->pathItems($value['pathItems']);
                }
                foreach (is_array($value['callbacks'] ?? null) ? $value['callbacks'] : [] as $name => $callback) {
                    if (is_array($callback) && !isset($callback[self::MARK])) {
                        $sealed['callbacks'][$name] = $run->pathItems($callback);
                    }
                }
            }
            $spec[$key] = $sealed;
        }
        $spec[UnresolvedRef::LIST_KEY] = $refs;

        return $spec;
    }

    /**
     * A definition reaches a reference directly or through another definition,
     * so repeat until no more are found.
     *
     * @param array<array-key, RecursiveSchema> $schemas
     */
    private function recursiveSchemas(array $schemas): void
    {
        do {
            $found = false;
            foreach ($schemas as $schema) {
                $ref = isset($this->recursive[spl_object_id($schema)]) ? null : $this->seal($schema->schema())[1];
                if ($ref !== null) {
                    $this->recursive[spl_object_id($schema)] = $ref;
                    $found = true;
                }
            }
            $this->memo = [];
        } while ($found);

        foreach ($schemas as $schema) {
            $sealed = $this->seal($schema->schema())[0];
            if (is_array($sealed)) {
                $schema->resolveTo($sealed);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $pathItems
     *
     * @return array<array-key, mixed>
     */
    private function pathItems(array $pathItems): array
    {
        foreach ($pathItems as $name => $pathItem) {
            [$sealed, $ref] = $this->seal($pathItem);
            if ($ref !== null && is_array($pathItem) && is_array($sealed)) {
                $pathItems[$name] = $this->pathItem($pathItem);
            } else {
                $pathItems[$name] = $sealed;
            }
        }

        return $pathItems;
    }

    /**
     * @param array<array-key, mixed> $pathItem one that reaches a reference
     *
     * @return array<array-key, mixed>
     */
    private function pathItem(array $pathItem): array
    {
        $shared = null;
        foreach ($pathItem as $key => $value) {
            if ($key !== 'additionalOperations' && !in_array($key, OpenApiOperationResolver::FIXED_OPERATION_FIELDS, true)) {
                [$pathItem[$key], $ref] = $this->seal($value);
                $shared ??= $ref;
            }
        }
        foreach (OpenApiOperationResolver::FIXED_OPERATION_FIELDS as $method) {
            if (is_array($pathItem[$method] ?? null)) {
                $pathItem[$method] = $shared ?? $this->seal($pathItem[$method])[1] ?? $pathItem[$method];
            }
        }
        $additional = $pathItem['additionalOperations'] ?? null;
        if (is_array($additional)) {
            foreach ($additional as $method => $operation) {
                $additional[$method] = $shared ?? $this->seal($operation)[1] ?? $operation;
            }
            $pathItem['additionalOperations'] = $additional[self::MARK] ?? $additional;
        }

        return $pathItem;
    }

    /** @return array{mixed, ?UnresolvedRef} the value with an object for each mark, and the first reference it reaches */
    private function seal(mixed $value): array
    {
        if ($value instanceof RecursiveSchema) {
            return [$value, $this->recursive[spl_object_id($value)] ?? null];
        }
        if (!is_array($value) || $value === []) {
            return [$value, null];
        }
        $mark = $value[self::MARK] ?? null;
        if ($mark instanceof UnresolvedRef) {
            return [$mark, $mark];
        }

        $count = count($value);
        $last = array_key_last($value);
        $seen = $this->memo[$count][$last] ?? null;
        if ($seen !== null && $seen[0] === $value) {
            return [$seen[1], $seen[2]];
        }

        $sealed = $value;
        $first = null;
        foreach ($value as $key => $child) {
            if (is_array($child) || $child instanceof RecursiveSchema) {
                [$sealedChild, $ref] = $this->seal($child);
                if ($ref !== null) {
                    $sealed[$key] = $sealedChild;
                    $first ??= $ref;
                }
            }
        }
        $this->memo[$count][$last] = [$value, $sealed, $first];

        return [$sealed, $first];
    }
}
