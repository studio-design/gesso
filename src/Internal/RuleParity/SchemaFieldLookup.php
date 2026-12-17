<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\RuleParity;

use Studio\Gesso\Validation\Strict\StrictRequiredSchemaWalker;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * Finds the schema a Laravel rule key (`a.*.b`) addresses inside a request
 * schema, reading `allOf` and nullable unions the way the strict-required
 * walker does.
 *
 * @internal Rule-parity implementation detail; not a public contract.
 *
 * @phpstan-type Lookup array{schema: ?array<string, mixed>, required: ?bool, stop: ?string}
 */
final class SchemaFieldLookup
{
    private function __construct() {}

    /**
     * `schema` is the raw (unfolded) leaf so the comparator still sees its
     * null branches; `required` is null when the leaf is reached through `*`.
     * `schema: null` with no `stop` means the spec does not declare the field.
     *
     * @param array<string, mixed> $rootSchema
     *
     * @return Lookup
     */
    public static function find(array $rootSchema, string $path): array
    {
        $node = $rootSchema;
        $required = null;
        foreach (self::split($path) as $segment) {
            $folded = StrictRequiredSchemaWalker::foldNullableUnions($node);
            if (self::isDisjunction($folded)) {
                return self::stop('schema_disjunction');
            }
            $additional = $folded['additionalProperties'] ?? null;
            if ($segment === '*') {
                $items = StrictRequiredSchemaWalker::collectItemsSchema($folded);
                $next = $items ?? (is_array($additional) ? $additional : null);
                if ($next === null) {
                    return self::stop('not_compared');
                }
                $node = $next;
                $required = null;

                continue;
            }
            $properties = StrictRequiredSchemaWalker::collectPropertyBranches($folded);
            if (array_key_exists($segment, $properties) || is_array($additional)) {
                $node = $properties[$segment] ?? $additional;
                $required = in_array($segment, StrictRequiredSchemaWalker::collectRequiredFromSchema($folded), true);

                continue;
            }
            // A free-form object (or an untyped node) accepts any key, and a
            // named key on an array is an index: neither says the field is missing.
            $types = self::types($folded);
            if (in_array('array', $types, true) || ($properties === [] && $additional !== false && ($types === [] || $types === ['object']))) {
                return self::stop('not_compared');
            }

            return ['schema' => null, 'required' => null, 'stop' => null];
        }

        if (self::isDisjunction(StrictRequiredSchemaWalker::foldNullableUnions($node))) {
            return self::stop('schema_disjunction');
        }

        return ['schema' => $node, 'required' => $required, 'stop' => null];
    }

    /**
     * Non-null `type` entries of a node, reading a 3.1 type array.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    public static function types(array $schema): array
    {
        $type = $schema['type'] ?? null;
        $types = is_array($type) ? $type : [$type];
        $out = [];
        foreach ($types as $entry) {
            if (is_string($entry) && $entry !== 'null') {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * Split on `.`, keeping `\.` as a literal dot (Laravel's escape).
     *
     * @return list<string>
     */
    private static function split(string $path): array
    {
        $segments = [];
        $current = '';
        $length = strlen($path);
        for ($i = 0; $i < $length; $i++) {
            if ($path[$i] === '\\' && ($path[$i + 1] ?? '') === '.') {
                $current .= '.';
                $i++;
            } elseif ($path[$i] === '.') {
                $segments[] = $current;
                $current = '';
            } else {
                $current .= $path[$i];
            }
        }
        $segments[] = $current;

        return $segments;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function isDisjunction(array $schema): bool
    {
        return is_array($schema['anyOf'] ?? null) || is_array($schema['oneOf'] ?? null);
    }

    /**
     * @return Lookup
     */
    private static function stop(string $reason): array
    {
        return ['schema' => null, 'required' => null, 'stop' => $reason];
    }
}
