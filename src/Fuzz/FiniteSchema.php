<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use Faker\Generator;
use InvalidArgumentException;
use Studio\Gesso\Spec\OpenApiRefResolver;

use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_fill_keys;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_pop;
use function array_push;
use function array_values;
use function array_walk_recursive;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function min;
use function rtrim;
use function serialize;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * The generators build values from a schema without references. This writes a
 * converted recursive schema out for them. The first recursive schema on the
 * way down is written out whole; where one of its members or items leads to a
 * recursive schema again stands the shortest form of that one: the required
 * members, and of those that lead on only what still accepts a value.
 *
 * The recursive schema accepts what the result accepts, unless a keyword
 * counts or negates matches (`oneOf`, `not`, `if`): check a value generated
 * from the result against the recursive schema.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class FiniteSchema
{
    /** Checking one value against more than this takes hundreds of megabytes. */
    private const MAX_NODES = 100_000;

    /** How a value is described: outside every recursive schema, by the first of them, below that one, or by a shortest form. */
    private const OUTSIDE = 0;

    private const FIRST = 1;
    private const BELOW = 2;
    private const SHORTEST = 3;

    /** @var array<array-key, mixed> the shortest form of each recursive definition that has one, by its `$defs` name */
    private array $forms = [];

    /** @var array<int, array<array-key, mixed>> the other definitions met since `$forms` last changed, by how they are written out; null for one that accepts nothing yet */
    private array $written = [];

    /** @var array<array-key, null|array<array-key, bool>> {@see self::asked()} of the definitions met */
    private array $asked = [];

    /** @var array<string, true> the definitions being written out with members another part asks for */
    private array $open = [];

    /** @var array<string, true> where the recursive definitions were declared */
    private array $origins = [];

    /**
     * @param array<array-key, mixed> $definitions
     * @param string $base what a reference to one of them starts with
     * @param array<array-key, true> $recursive those that lead back to themselves
     */
    private function __construct(
        private readonly array $definitions,
        private readonly string $base,
        private readonly array $recursive,
    ) {
        foreach ($recursive as $name => $_) {
            $origin = $definitions[$name][OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION] ?? null;
            if (is_array($origin)) {
                $this->origins[implode('#', $origin)] = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $schema as the converter returns it
     *
     * @return array<string, mixed> `$schema` itself when it holds no reference
     *
     * @throws RecursiveSchemaNotGenerated when no finite value satisfies it
     */
    public static function of(array $schema): array
    {
        $definitions = $schema['$defs'] ?? null;
        if (!is_array($definitions) || !is_string($schema['$id'] ?? null)) {
            return $schema;
        }
        $base = rtrim($schema['$id'], '#') . '#/$defs/';
        $root = $schema;
        unset($root['$defs']);
        $pending = self::references($root, $base);
        if ($pending === []) {
            return $schema;
        }

        $references = [];
        while ($pending !== []) {
            $name = array_pop($pending);
            if (!isset($references[$name])) {
                $references[$name] = self::references($definitions[$name] ?? [], $base);
                array_push($pending, ...$references[$name]);
            }
        }

        $self = new self($definitions, $base, self::recursive($references));
        $self->findForms();
        /** @var null|array<string, mixed> $finite */
        $finite = $self->value($root, self::OUTSIDE);
        if ($finite === null) {
            $endless = array_key_first(array_diff_key($self->recursive, $self->forms));
            $origin = $definitions[$endless][OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION] ?? null;

            throw new RecursiveSchemaNotGenerated(sprintf(
                'no finite value exists for %s: a required member leads back to it at every depth.',
                is_array($origin) ? implode('#', $origin) : $endless,
            ));
        }
        $left = self::MAX_NODES;
        if (self::exceeds($finite, $left)) {
            throw new RecursiveSchemaNotGenerated(sprintf('written out for generation, the schema has more than %d parts.', self::MAX_NODES));
        }

        return $finite;
    }

    /**
     * A value for a schema, checked against it when it was written out.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $finite {@see self::of()} of it
     *
     * @throws FuzzGenerationException
     * @throws RecursiveSchemaNotGenerated
     */
    public static function generate(array $schema, array $finite, ?Generator $faker, int $iteration): mixed
    {
        if ($finite === $schema) {
            return SchemaDataGenerator::generateValid($schema, $faker, $iteration);
        }

        try {
            $value = SchemaDataGenerator::generateValid($finite, $faker, $iteration);
        } catch (FuzzGenerationException|InvalidArgumentException $e) {
            throw RecursiveSchemaNotGenerated::noCase($e);
        }
        if (!SchemaValueValidator::isValid($value, $schema)) {
            throw RecursiveSchemaNotGenerated::noCase();
        }

        return $value;
    }

    /** @param array<array-key, mixed> $schema */
    private static function exceeds(array $schema, int &$left): bool
    {
        foreach ($schema as $part) {
            if (is_array($part) && (--$left < 0 || self::exceeds($part, $left))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array-key> the definitions a schema refers to */
    private static function references(mixed $schema, string $base): array
    {
        $names = [];
        $nodes = [$schema];
        array_walk_recursive($nodes, static function (mixed $value, int|string $key) use (&$names, $base): void {
            if ($key === '$ref' && is_string($value) && str_starts_with($value, $base)) {
                $names[substr($value, strlen($base))] = true;
            }
        });

        return array_keys($names);
    }

    /**
     * @param array<array-key, list<array-key>> $references by the definition they are in
     *
     * @return array<array-key, true>
     */
    private static function recursive(array $references): array
    {
        $recursive = [];
        foreach ($references as $name => $pending) {
            $seen = [];
            while ($pending !== []) {
                $next = array_pop($pending);
                if ($next === $name) {
                    $recursive[$name] = true;

                    break;
                }
                if (!isset($seen[$next])) {
                    $seen[$next] = true;
                    array_push($pending, ...$references[$next]);
                }
            }
        }

        return $recursive;
    }

    /**
     * @param null|array<array-key, bool> $one
     * @param null|array<array-key, bool> $other
     *
     * @return null|array<array-key, bool>
     */
    private static function together(?array $one, ?array $other): ?array
    {
        if ($one === null || $other === null) {
            return null;
        }
        foreach ($other as $name => $always) {
            $one[$name] = $always || ($one[$name] ?? false);
        }

        return $one;
    }

    /**
     * Each round finds the definitions that accept a value without those no
     * earlier round found a form for. A form counts from the next round on,
     * or the forms of one round would nest into each other.
     */
    private function findForms(): void
    {
        do {
            $found = [];
            foreach (array_diff_key($this->recursive, $this->forms) as $name => $_) {
                $form = $this->form($this->definitions[$name], self::SHORTEST, $this->askedBy($name));
                if ($form !== null) {
                    $found[$name] = $form;
                }
            }
            $this->forms += $found;
            $this->written = [];
        } while ($found !== []);
    }

    /**
     * The members the parts of a schema ask a value for, or null when one
     * counts them: true for a member every value needs, false for one that
     * only an alternative or a condition asks for.
     *
     * @return null|array<array-key, bool>
     */
    private function asked(mixed $schema): ?array
    {
        if (!is_array($schema)) {
            return [];
        }
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        if (($schema['minProperties'] ?? 0) > count($required)) {
            return null;
        }
        $asked = array_fill_keys($required, true);
        foreach ($schema as $keyword => $value) {
            $parts = match ($keyword) {
                'allOf', 'anyOf', 'oneOf', 'dependentSchemas', 'dependencies', 'dependentRequired' => (array) $value,
                'not', 'if', 'then', 'else' => [$value],
                default => [],
            };
            foreach ($parts as $part) {
                $more = is_array($part) && array_is_list($part) ? array_fill_keys($part, true) : $this->asked($part);
                $asked = self::together($asked, $keyword === 'allOf' || $more === null ? $more : array_fill_keys(array_keys($more), false));
            }
        }
        $name = $this->reference($schema);

        return $name === null ? $asked : self::together($asked, $this->askedBy($name));
    }

    /** @return null|array<array-key, bool> */
    private function askedBy(int|string $name): ?array
    {
        if (!array_key_exists($name, $this->asked)) {
            $this->asked[$name] = $this->asked($this->definitions[$name] ?? null);
        }

        return $this->asked[$name];
    }

    /** @param array<array-key, mixed> $schema */
    private function reference(array $schema): ?string
    {
        $reference = $schema['$ref'] ?? null;

        return is_string($reference) && str_starts_with($reference, $this->base) ? substr($reference, strlen($this->base)) : null;
    }

    /** @param null|array<array-key, bool> $asked */
    private function definition(string $name, int $as, ?array $asked): mixed
    {
        $recursive = isset($this->recursive[$name]);
        if ($recursive && $as === self::OUTSIDE) {
            $as = self::FIRST;
        } elseif ($recursive && $as === self::BELOW) {
            $as = self::SHORTEST;
        }
        $schema = $this->definitions[$name] ?? true;
        $own = $this->askedBy($name);
        if ($as >= self::BELOW && $own !== null && ($asked === null || array_diff_assoc($asked, $own) !== [])) {
            // Another part of the same value asks for more than its form holds.
            $key = $as . $name . "\0" . serialize($asked);
            if (isset($this->open[$key])) {
                return null;
            }
            $this->open[$key] = true;
            $form = $this->form($schema, $as, $asked);
            unset($this->open[$key]);

            return $form;
        }
        if ($recursive && $as === self::SHORTEST) {
            return $this->forms[$name] ?? null;
        }
        if (!array_key_exists($name, $this->written[$as] ?? [])) {
            $this->written[$as][$name] = $this->form($schema, $as, $own);
        }

        return $this->written[$as][$name];
    }

    /** The schema of one value without references, or null when it accepts none yet. */
    private function value(mixed $schema, int $as): mixed
    {
        return $this->form($schema, $as, $this->asked($schema));
    }

    /**
     * One of the schemas that apply to a value.
     *
     * @param null|array<array-key, bool> $asked what they ask for together, {@see self::asked()}
     */
    private function form(mixed $schema, int $as, ?array $asked): mixed
    {
        if (!is_array($schema)) {
            return $schema;
        }
        $reference = $this->reference($schema);
        if ($reference !== null) {
            return $this->definition($reference, $as, $asked);
        }
        // Nothing refers to them any more, and two copies may not share an `$id`.
        unset($schema['$defs'], $schema['$id']);

        $origin = $schema[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION] ?? null;
        if ($as === self::OUTSIDE && is_array($origin) && isset($this->origins[implode('#', $origin)])) {
            $as = self::FIRST;
        }
        $below = $as === self::FIRST ? self::BELOW : $as;
        if ($as >= self::BELOW && isset($schema['properties'])) {
            $schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION] = true;
        }
        $declared = $schema;

        foreach ($schema as $keyword => $value) {
            if (!is_array($value) || $value === []) {
                continue;
            }
            switch ($keyword) {
                case 'properties':
                    foreach ($value as $name => $member) {
                        $value[$name] = $as === self::SHORTEST && $asked !== null && !isset($asked[$name]) ? null : $this->value($member, $below);
                        if ($value[$name] === null) {
                            if ($asked[$name] ?? in_array((string) $name, (array) ($schema['required'] ?? []), true)) {
                                return $this->otherwise($declared, 'object', $as, $asked);
                            }
                            $value[$name] = false;
                        }
                    }
                    $schema[$keyword] = $value;

                    break;
                case 'allOf':
                case 'anyOf':
                case 'oneOf':
                    $branches = [];
                    foreach ($value as $branch) {
                        $form = $this->part($branch, $as, $asked);
                        if ($form !== null) {
                            $branches[] = $form;
                        } elseif ($keyword === 'allOf') {
                            return null;
                        }
                    }
                    if ($branches === []) {
                        return null;
                    }
                    $schema[$keyword] = $branches;

                    break;
                case 'items':
                case 'prefixItems':
                    if (!array_is_list($value)) {
                        $schema[$keyword] = $this->value($value, $below);
                        $length = $schema[$keyword] === null ? count((array) ($schema['prefixItems'] ?? [])) : null;
                    } else {
                        // A tuple ends before the first place without a value.
                        $places = [];
                        foreach ($value as $place) {
                            $form = $this->value($place, $below);
                            if ($form === null) {
                                break;
                            }
                            $places[] = $form;
                        }
                        $schema[$keyword] = $places === [] ? null : $places;
                        $length = count($places) < count($value) ? count($places) : null;
                    }
                    if ($schema[$keyword] === null) {
                        unset($schema[$keyword]);
                    }
                    if ($length !== null) {
                        if (($schema['minItems'] ?? 0) > $length) {
                            return $this->otherwise($declared, 'array', $as, $asked);
                        }
                        $schema['maxItems'] = min($schema['maxItems'] ?? $length, $length);
                    }

                    break;
                case 'contains':
                    $form = $this->value($value, $below);
                    if ($form === null && ($schema['minContains'] ?? 1) > 0) {
                        return $this->otherwise($declared, 'array', $as, $asked);
                    }
                    $schema[$keyword] = $form ?? false;

                    break;
                case 'patternProperties':
                case 'dependentSchemas':
                    foreach ($value as $name => $member) {
                        $schema[$keyword][$name] = ($keyword === 'patternProperties' ? $this->value($member, $below) : $this->part($member, $as, $asked)) ?? false;
                    }

                    break;
                case 'additionalProperties':
                case 'unevaluatedProperties':
                case 'propertyNames':
                case 'additionalItems':
                case 'unevaluatedItems':
                case 'contentSchema':
                    $schema[$keyword] = $this->value($value, $below) ?? false;

                    break;
                case 'if':
                case 'then':
                case 'else':
                case 'not':
                    $schema[$keyword] = $this->part($value, $as, $asked) ?? false;

                    break;
            }
        }

        return $schema;
    }

    /**
     * A schema inside another one that applies to the same value.
     *
     * @param null|array<array-key, bool> $asked
     */
    private function part(mixed $schema, int $as, ?array $asked): mixed
    {
        return $this->form($schema, $as, self::together($asked, $this->asked($schema)));
    }

    /**
     * The schema for the other types it allows, when no value of this one ends.
     *
     * @param array<array-key, mixed> $schema
     * @param null|array<array-key, bool> $asked
     */
    private function otherwise(array $schema, string $type, int $as, ?array $asked): mixed
    {
        $schema['type'] = array_values(array_diff((array) ($schema['type'] ?? []), [$type]));
        if ($schema['type'] === []) {
            return null;
        }
        if ($type === 'object') {
            unset($schema['properties']);
        } else {
            unset($schema['items'], $schema['prefixItems'], $schema['contains']);
        }

        return $this->form($schema, $as, $asked);
    }
}
