<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\RuleParity;

use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Validation\Strict\StrictRequiredSchemaWalker;

use function array_diff;
use function array_push;
use function count;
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
            $nodes = self::conjuncts($node);
            if (self::hasDisjunction($nodes)) {
                return self::stop('schema_disjunction');
            }
            $additional = self::subschemas($nodes, 'additionalProperties');
            if ($segment === '*') {
                $next = self::conjoin(self::subschemas($nodes, 'items')) ?? self::conjoin($additional);
                if ($next === null) {
                    return self::stop('not_compared');
                }
                $node = $next;
                $required = null;

                continue;
            }
            // A boolean subschema declares the field without constraining it
            // (`true`) or forbids sending it (`false`): nothing to compare.
            $declared = self::subschemas($nodes, 'properties', $segment);
            foreach ($nodes as $conjunct) {
                $value = is_array($conjunct['properties'] ?? null) ? ($conjunct['properties'][$segment] ?? null) : null;
                if ($value === false || ($value === true && $declared === [])) {
                    return self::stop('not_compared');
                }
            }
            $next = self::conjoin($declared) ?? self::conjoin($additional);
            if ($next !== null) {
                $node = $next;
                $required = false;
                foreach ($nodes as $conjunct) {
                    $required = $required || (is_array($conjunct['required'] ?? null) && in_array($segment, $conjunct['required'], true));
                }

                continue;
            }
            // A free-form object (or an untyped node) accepts any key, and a
            // named key on an array is an index: neither says the field is missing.
            $types = [];
            $declaresProperties = false;
            $closed = false;
            foreach ($nodes as $conjunct) {
                $types = [...$types, ...self::types($conjunct)];
                $declaresProperties = $declaresProperties || (is_array($conjunct['properties'] ?? null) && $conjunct['properties'] !== []);
                $closed = $closed || ($conjunct['additionalProperties'] ?? null) === false;
            }
            if (in_array('array', $types, true) || (!$declaresProperties && !$closed && array_diff($types, ['object']) === [])) {
                return self::stop('not_compared');
            }

            return ['schema' => null, 'required' => null, 'stop' => null];
        }

        if (self::hasDisjunction(self::conjuncts($node))) {
            return self::stop('schema_disjunction');
        }

        return ['schema' => RecursiveSchema::unfold($node), 'required' => $required, 'stop' => null];
    }

    /**
     * The node and every `allOf` branch beneath it, each with its nullable
     * union folded, so their keywords can be read as one conjunction.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<array<string, mixed>>
     */
    public static function conjuncts(array $schema): array
    {
        $schema = StrictRequiredSchemaWalker::foldNullableUnions(RecursiveSchema::unfold($schema));
        $out = [$schema];
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            if (is_array($branch)) {
                array_push($out, ...self::conjuncts($branch));
            }
        }

        return $out;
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
     * A union left after folding, at any depth of `allOf`, has no single
     * schema to compare with.
     *
     * @param list<array<string, mixed>> $nodes
     */
    private static function hasDisjunction(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (is_array($node['anyOf'] ?? null) || is_array($node['oneOf'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Schema-valued `$keyword` (or `$keyword[$name]`) of every conjunct.
     *
     * @param list<array<string, mixed>> $nodes
     *
     * @return list<array<string, mixed>>
     */
    private static function subschemas(array $nodes, string $keyword, ?string $name = null): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $value = $node[$keyword] ?? null;
            if ($name !== null) {
                $value = is_array($value) ? ($value[$name] ?? null) : null;
            }
            if (is_array($value)) {
                $out[] = $value;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $schemas
     *
     * @return null|array<string, mixed>
     */
    private static function conjoin(array $schemas): ?array
    {
        return match (count($schemas)) {
            0 => null,
            1 => $schemas[0],
            default => ['allOf' => $schemas],
        };
    }

    /**
     * @return Lookup
     */
    private static function stop(string $reason): array
    {
        return ['schema' => null, 'required' => null, 'stop' => $reason];
    }
}
