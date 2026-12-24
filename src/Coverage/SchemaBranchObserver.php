<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

use Closure;
use Opis\JsonSchema\Helper;
use stdClass;
use Studio\Gesso\Internal\SchemaCount;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Throwable;

use function array_diff;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_pop;
use function array_search;
use function count;
use function explode;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;
use function property_exists;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Walks one validated response body against its media-type schema and
 * records which side of each schema location the body took (issue #742):
 * `nullable` (null or not), `array` (empty or not, issue #857),
 * `property` (an optional property present or absent, issue #857) and
 * `enum` (which declared value, issue #867).
 *
 * The walk follows plain `properties` and homogeneous `items` only, and stops
 * at any node that carries a keyword which can make one side impossible
 * (combiners, `const`, `discriminator`, …): there, "never null" could be a
 * property of the schema rather than a gap in the tests. An `enum` node gets
 * its own row and is not walked further. In a recursive schema it stops at the
 * first reference back to a schema it is already inside, so the rows do not
 * grow with the depth of a body.
 *
 * An `array` or `property` row lists only outcomes proven possible: the one
 * the body showed, and the other one only when a copy of the body changed to
 * show it passed the same whole-body validation (`$accepts`). No keyword
 * reasoning adds an outcome, so a row with one outcome is reached but not
 * judged. The first instance of a location in a body is tried, and a
 * property it could not prove is retried once on a later object with other
 * keys ({@see self::LATER_INSTANCES}); arrays are not retried. A property is
 * never added to an object already at its `maxProperties`.
 * These proofs share {@see self::STRUCTURE_PROOF_BUDGET} per body; a
 * location the budget cannot pay for stays unjudged.
 *
 * An `enum` row lists the declared values the bodies showed, and each other
 * one only once the first instance in a body, replaced by it, passed the
 * same whole-body validation. Those proofs share {@see self::PROOF_BUDGET}
 * per body; a row the budget or a throwing proof cut short is marked
 * `incomplete`.
 *
 * A `oneOf` or `anyOf` row (issue #867) lists the branches that alone
 * matched an instance, by raw index. Which branch matched is found by
 * validating the instance against each branch, so only a union where that
 * gives the answer the whole-body validation gave is recorded: no sibling
 * keyword in {@see self::UNION_STOP_KEYWORDS}, and no branch that refers
 * outside itself ({@see self::BRANCH_STOP_KEYWORDS}). Those checks share
 * {@see self::PROBE_BUDGET} per body. A branch no instance matched alone is
 * listed only once a copy of the body, its first instance replaced by a
 * value that matches that branch alone, passed the whole-body validation;
 * these proofs share {@see self::PROOF_BUDGET} with `enum`.
 *
 * @internal Owned by {@see SchemaBranchTracker}'s recording path.
 *
 * @phpstan-import-type SchemaBranchRow from SchemaBranchTracker
 */
final class SchemaBranchObserver
{
    public const KIND_NULLABLE = 'nullable';
    public const NULL = 'null';
    public const NON_NULL = 'non_null';
    public const KIND_ARRAY = 'array';
    public const EMPTY = 'empty';
    public const NON_EMPTY = 'non_empty';
    public const KIND_PROPERTY = 'property';
    public const PRESENT = 'present';
    public const ABSENT = 'absent';
    public const KIND_ENUM = 'enum';
    public const KIND_ONE_OF = 'oneOf';
    public const KIND_ANY_OF = 'anyOf';

    /**
     * Whole-body validations an `enum` row may spend per body. Charged per
     * untried value in visit order, before looking at what earlier bodies
     * proved, so the rows a body cuts short do not depend on which worker
     * saw which body.
     */
    public const PROOF_BUDGET = 32;

    /**
     * Branch validations of `oneOf` / `anyOf` instances per body, charged in
     * visit order whatever earlier bodies showed, for the same reason.
     */
    public const PROBE_BUDGET = 512;

    /**
     * Whole-body validations the `array` and `property` rows may spend per
     * body, apart from {@see self::PROOF_BUDGET}. Charged per candidate in
     * visit order, before looking at what earlier bodies proved, for the same
     * reason; a location it cannot pay for stays unjudged.
     */
    public const STRUCTURE_PROOF_BUDGET = 100;

    /**
     * Objects kept per object location after the first in a body. A property
     * the first object could not prove is retried once, on the first of them
     * with other keys.
     */
    public const LATER_INSTANCES = 3;

    /**
     * A value each `format` accepts, tried where opis rejects the empty
     * string. Other formats accept `""` or are not checked by opis.
     */
    public const FORMAT_SAMPLES = [
        'date' => '1970-01-01',
        'time' => '00:00:00Z',
        'date-time' => '1970-01-01T00:00:00Z',
        'duration' => 'P1D',
        'uri' => 'https://example.com/',
        'iri' => 'https://example.com/',
        'ipv4' => '192.0.2.1',
        'ipv6' => '2001:db8::1',
        'hostname' => 'example.com',
        'idn-hostname' => 'example.com',
        'uuid' => '00000000-0000-4000-8000-000000000000',
        'email' => 'a@example.com',
        'idn-email' => 'a@example.com',
        'relative-json-pointer' => '0',
    ];

    private const OTHER = [
        self::EMPTY => self::NON_EMPTY, self::NON_EMPTY => self::EMPTY,
        self::PRESENT => self::ABSENT, self::ABSENT => self::PRESENT,
    ];

    /**
     * Keywords that stop the walk at their node. Each can make one side of a
     * location below it impossible, or selects a subschema this walk does
     * not evaluate.
     */
    private const STOP_KEYWORDS = [
        'allOf' => true, 'anyOf' => true, 'oneOf' => true, 'not' => true,
        'if' => true, 'then' => true, 'else' => true,
        'dependentSchemas' => true, 'dependencies' => true, 'patternProperties' => true,
        'contains' => true, 'minContains' => true, 'maxContains' => true,
        'const' => true, 'discriminator' => true, '$ref' => true, '$dynamicRef' => true, '$recursiveRef' => true,
    ];

    /**
     * {@see self::STOP_KEYWORDS} that still stop the walk at a `oneOf` /
     * `anyOf` node: the ones that select or exclude a branch by more than
     * its own match.
     */
    private const UNION_STOP_KEYWORDS = [
        'allOf' => true, 'not' => true, 'if' => true, 'then' => true, 'else' => true,
        'dependentSchemas' => true, 'dependencies' => true, 'patternProperties' => true,
        'contains' => true, 'minContains' => true, 'maxContains' => true,
        'const' => true, 'discriminator' => true, '$ref' => true, '$dynamicRef' => true, '$recursiveRef' => true,
    ];

    /**
     * Keywords anywhere in a branch that make its own validation differ from
     * its evaluation inside the whole schema: references and the resources
     * they resolve against, discriminator narrowing, and `$data`.
     */
    private const BRANCH_STOP_KEYWORDS = [
        '$ref' => true, '$dynamicRef' => true, '$recursiveRef' => true, '$id' => true, '$anchor' => true,
        '$dynamicAnchor' => true, '$recursiveAnchor' => true, 'discriminator' => true, '$data' => true,
    ];

    /**
     * Keywords the zero value of the schema's type ("", 0, false, [], {},
     * null) always satisfies, so it is worth one whole-body validation.
     */
    private const ZERO_SAFE = [
        'type' => true, 'nullable' => true, 'title' => true, 'description' => true, '$comment' => true,
        'default' => true, 'example' => true, 'examples' => true, 'deprecated' => true, 'readOnly' => true,
        'externalDocs' => true, 'xml' => true,
        'maxLength' => true, 'multipleOf' => true, 'maxItems' => true, 'uniqueItems' => true, 'items' => true,
        'prefixItems' => true, 'unevaluatedItems' => true, 'maxProperties' => true, 'properties' => true,
        'additionalProperties' => true, 'patternProperties' => true, 'propertyNames' => true,
        'unevaluatedProperties' => true, 'dependentRequired' => true, 'format' => true,
    ];

    /**
     * The `enum` nodes of the body being observed: pointer => {@see self::members()}
     * and the path of its first recorded instance; null without a row. A
     * property rather than one more by-reference argument of {@see self::visit()},
     * which measurably slows every walk; {@see self::observe()} resets it.
     *
     * @var array<string, null|array{array{array<array-key, mixed>, array<array-key, string>}, null|list<int|string>}>
     */
    private static array $enums = [];

    /**
     * The `oneOf` / `anyOf` nodes of the body being observed, as
     * {@see self::$enums}: pointer => the branches, the nearest declared
     * `$schema` (3.1+), whether an OpenAPI 3.0 `nullable` null is skipped,
     * the path of its first recorded instance, and the probes one instance
     * costs; null without a row.
     *
     * @var array<string, null|array{list<mixed>, null|string, bool, null|list<int|string>, int}>
     */
    private static array $unions = [];

    /**
     * The object locations of the body being observed, as {@see self::$enums}:
     * pointer => the schema node, and the paths of its first object and up
     * to {@see self::LATER_INSTANCES} more. Kept per object rather than per
     * property, which would slow the walk of every list.
     *
     * @var array<string, array{array<array-key, mixed>, list<list<int|string>>}>
     */
    private static array $objects = [];

    /** @var array<array-key, mixed> the media-type schema being walked */
    private static array $root = [];

    /**
     * The recursive references of the body being observed, as
     * {@see self::$enums}: pointer => the schema to walk there; null where the
     * walk is already inside that schema.
     *
     * @var array<string, null|array<array-key, mixed>>
     */
    private static array $references = [];

    /** @var null|Closure(string, array<array-key, mixed>, mixed): bool */
    private static ?Closure $acceptsBranch = null;
    private static int $probes = 0;

    private function __construct() {}

    /**
     * @param mixed $body the value the validator accepted: objects as `stdClass`, lists as arrays.
     *                    It may be the caller's own, so only copies are edited
     * @param array<array-key, mixed> $schema the `$ref`-inlined media-type schema
     * @param null|Closure(mixed): bool $accepts whole-body validation of a changed copy; null proves nothing
     * @param array<string, SchemaBranchRow> $known rows already held for this response: an outcome
     *                                              they hold is not proven again
     * @param null|Closure(string, array<array-key, mixed>, mixed): bool $acceptsBranch whether a value
     *                                                                                  passes one union branch, given a key unique to it in this schema; null decides no union
     *
     * @return array<string, SchemaBranchRow> schema pointer => row
     */
    public static function observe(mixed $body, array $schema, OpenApiVersion $version, ?Closure $accepts = null, array $known = [], ?Closure $acceptsBranch = null): array
    {
        $rows = [];
        $firsts = [];
        $isOas30 = $version === OpenApiVersion::V3_0;
        self::$enums = [];
        self::$unions = [];
        self::$objects = [];
        self::$references = [];
        self::$root = $schema;
        self::$acceptsBranch = $acceptsBranch;
        self::$probes = self::PROBE_BUDGET;

        self::visit($schema, '', $body, [], $isOas30, $rows, $firsts);
        $enums = self::$enums;
        $unions = self::$unions;
        $objects = self::$objects;
        self::$enums = [];
        self::$unions = [];
        self::$objects = [];
        self::$references = [];
        self::$root = [];

        if ($accepts !== null) {
            $budget = self::STRUCTURE_PROOF_BUDGET;
            // Which object is retried, and what it costs, depends on the body
            // alone; an outcome already held only skips the validation.
            $retryAt = self::retryObjects($body, $objects);
            foreach ($firsts as $pointer => [$path, $name, $child]) {
                if (count($rows[$pointer]['outcomes']) !== 1) {
                    continue;
                }
                $other = self::OTHER[(string) array_key_first($rows[$pointer]['outcomes'])];
                $candidates = $other === self::PRESENT || $other === self::NON_EMPTY ? self::candidates($child) : [null];
                if ($candidates === [] || count($candidates) > $budget) {
                    continue;
                }
                $budget -= count($candidates);
                if (!isset($known[$pointer]['outcomes'][$other]) && self::proves($accepts, $body, $path, $name, $other, $candidates)) {
                    $rows[$pointer]['outcomes'][$other] = false;
                }
            }

            foreach ($retryAt === [] ? [] : $firsts as $pointer => [, $name]) {
                if ($budget === 0) {
                    break;
                }
                $outcomes = $rows[$pointer]['outcomes'];
                // one outcome after the walk; a `false` is one the first instance proved
                if ($name === null || (count($outcomes) !== 1 && !in_array(false, $outcomes, true))) {
                    continue;
                }
                $other = self::OTHER[(string) array_search(true, $outcomes, true)];
                $parent = substr($pointer, 0, -strlen('/properties/' . OpenApiRefResolver::escapePointerSegment($name)));
                if (!isset($retryAt[$parent])) {
                    continue;
                }
                [$node, $path, $full] = $retryAt[$parent];
                $candidates = $other === self::PRESENT ? self::candidates($full ? false : $node['properties'][$name] ?? null) : [null];
                if ($candidates === [] || count($candidates) > $budget) {
                    continue;
                }
                $budget -= count($candidates);
                if (!isset($rows[$pointer]['outcomes'][$other]) && !isset($known[$pointer]['outcomes'][$other]) &&
                    self::proves($accepts, $body, $path, $name, $other, $candidates)) {
                    $rows[$pointer]['outcomes'][$other] = false;
                }
            }
        }

        $budget = self::PROOF_BUDGET;
        foreach ($enums as $pointer => $enum) {
            if ($enum === null || $enum[1] === null) {
                continue;
            }
            [$members, $path] = $enum;
            foreach ($members[0] as $token => $member) {
                $token = (string) $token;
                if (isset($rows[$pointer]['outcomes'][$token])) {
                    continue;
                }
                if ($budget === 0 || $accepts === null) {
                    $rows[$pointer]['incomplete'] = true;

                    break;
                }
                $budget--;
                if (isset($known[$pointer]['outcomes'][$token])) {
                    continue;
                }

                try {
                    if ($accepts(self::changed($body, $path, null, null, ObjectConverter::convert($member)))) {
                        $rows[$pointer]['outcomes'][$token] = false;
                    }
                } catch (Throwable) {
                    // unlike the other kinds, a throw leaves the row unfinished rather than unproven
                    $rows[$pointer]['incomplete'] = true;
                }
            }
        }

        foreach ($unions as $pointer => $union) {
            if ($union === null || $union[3] === null) {
                continue;
            }
            foreach ($union[0] as $index => $branch) {
                if (isset($rows[$pointer]['outcomes'][$index])) {
                    continue;
                }
                $candidates = [];
                foreach (self::candidates($branch) as $candidate) {
                    if ($candidate !== null || !$union[2]) {
                        $candidates[] = $candidate;
                    }
                }
                if ($candidates === []) {
                    continue;
                }
                // every candidate is charged, whole and probes, before looking at
                // what earlier bodies proved, so the budget left does not depend on them
                if ($accepts === null || $budget < count($candidates) || !self::charge(count($candidates) * $union[4])) {
                    $rows[$pointer]['incomplete'] = true;

                    break;
                }
                $budget -= count($candidates);
                if (isset($known[$pointer]['outcomes'][$index])) {
                    continue;
                }
                foreach ($candidates as $candidate) {
                    $match = self::matched($union, $pointer, $candidate, charged: true);

                    try {
                        if ($match === $index && $accepts(self::changed($body, $union[3], null, null, $candidate))) {
                            $rows[$pointer]['outcomes'][(string) $index] = false;

                            break;
                        }
                    } catch (Throwable) {
                        $match = false;
                    }
                    if ($match === false) {
                        $rows[$pointer]['incomplete'] = true;

                        break;
                    }
                }
            }
        }
        self::$acceptsBranch = null;

        return $rows;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<int|string> $path instance path of `$value`
     * @param array<string, SchemaBranchRow> $rows
     * @param array<string, array{list<int|string>, null|string, mixed}> $firsts pointer => first instance: path of
     *                                                                           the object or array, property name, schema a new value must satisfy
     */
    private static function visit(array $node, string $pointer, mixed $value, array $path, bool $isOas30, array &$rows, array &$firsts): void
    {
        if (array_intersect_key($node, self::STOP_KEYWORDS) !== []) {
            if (isset($node[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
                if (!array_key_exists($pointer, self::$references)) {
                    $way = self::way($pointer);
                    $target = array_pop($way);
                    self::$references[$pointer] = in_array($target, $way, true) ? null : $target;
                }
                if (self::$references[$pointer] !== null) {
                    self::visit(self::$references[$pointer], $pointer, $value, $path, $isOas30, $rows, $firsts);
                }
            } elseif (isset($node['oneOf']) || isset($node['anyOf'])) {
                self::noteUnion($node, $pointer, $value, $path, $isOas30, $rows);
            }

            return;
        }

        if (isset($node['enum'])) {
            self::noteEnum($node['enum'], $pointer . '/enum', $value, $path, $rows);

            return;
        }

        $nullablePointer = self::nullablePointer($node, $pointer, $isOas30);
        if ($nullablePointer !== null) {
            $rows[$nullablePointer] ??= [
                'kind' => self::KIND_NULLABLE,
                'outcomes' => [self::NON_NULL => false, self::NULL => false],
            ];
            $rows[$nullablePointer]['outcomes'][$value === null ? self::NULL : self::NON_NULL] = true;
        }

        if ($value instanceof stdClass && is_array($node['properties'] ?? null)) {
            if (!isset(self::$objects[$pointer])) {
                self::$objects[$pointer] = [$node, [$path]];
            } elseif (!isset(self::$objects[$pointer][1][self::LATER_INSTANCES])) {
                self::$objects[$pointer][1][] = $path;
            }
            $properties = $node['properties'];
            // One more property fails here whatever its value (issue #1012),
            // and `false` has no candidate value to try. Exactly at the bound:
            // an accepted object above it shows the keyword did not apply.
            // Decided per instance, never per pointer, because another object
            // at this location may have room.
            if (isset($node['maxProperties']) && count(get_object_vars($value)) === SchemaCount::normalize($node['maxProperties'])) {
                foreach ($properties as $name => $_) {
                    if (!property_exists($value, (string) $name)) {
                        $properties[$name] = false;
                    }
                }
            }
            $required = [];
            foreach (is_array($node['required'] ?? null) ? $node['required'] : [] as $name) {
                if (is_string($name)) {
                    $required[$name] = true;
                }
            }
            foreach ($properties as $name => $child) {
                $name = (string) $name;
                $childPointer = $pointer . '/properties/' . OpenApiRefResolver::escapePointerSegment($name);
                // property_exists: a present `null` is an observation, an absent key is not.
                $present = property_exists($value, $name);
                if (!isset($required[$name])) {
                    self::note($rows, $firsts, $childPointer, self::KIND_PROPERTY, $present ? self::PRESENT : self::ABSENT, [$path, $name, $child]);
                }
                if ($present && is_array($child)) {
                    self::visit($child, $childPointer, $value->{$name}, [...$path, $name], $isOas30, $rows, $firsts);
                }
            }

            return;
        }

        if (!is_array($value) || !array_is_list($value) || !array_key_exists('items', $node)) {
            return;
        }
        $items = $node['items'];
        // tuple-form `items` (a list of schemas) is neither recorded nor walked
        if (is_array($items) && $items !== [] && array_is_list($items)) {
            return;
        }
        $minItems = $node['minItems'] ?? null;
        if (!is_int($minItems) || $minItems < 1) {
            // With `prefixItems`, the row is about the length of the whole array.
            $prefix = $node['prefixItems'] ?? null;
            $child = is_array($prefix) && $prefix !== [] && array_is_list($prefix) ? $prefix[0] : $items;
            self::note($rows, $firsts, $pointer . '/items', self::KIND_ARRAY, $value === [] ? self::EMPTY : self::NON_EMPTY, [$path, null, $child]);
        }
        if (is_array($items) && !array_key_exists('prefixItems', $node)) {
            foreach ($value as $index => $element) {
                self::visit($items, $pointer . '/items', $element, [...$path, $index], $isOas30, $rows, $firsts);
            }
        }
    }

    /**
     * A separate method so {@see self::visit()}, called for every node, keeps
     * its few local variables.
     *
     * @param list<int|string> $path
     * @param array<string, SchemaBranchRow> $rows
     */
    private static function noteEnum(mixed $enum, string $pointer, mixed $value, array $path, array &$rows): void
    {
        if (!array_key_exists($pointer, self::$enums)) {
            $members = self::members($enum);
            self::$enums[$pointer] = $members === false ? null : [$members, null];
        }
        $members = self::$enums[$pointer];
        // A value equal to no member is the `null` the OpenAPI 3.0
        // converter adds for `nullable: true`: not a declared value.
        $token = $members === null ? null : self::tokenOf($members[0], $value);
        if ($token !== null) {
            $rows[$pointer] ??= ['kind' => self::KIND_ENUM, 'outcomes' => []];
            $rows[$pointer]['outcomes'][$token] = true;
            self::$enums[$pointer][1] ??= $path;
        }
    }

    /**
     * Record which branch of each `oneOf` / `anyOf` of `$node` matched
     * `$value` alone. An instance two branches match, or none, records
     * nothing; one the budget or a throwing probe left undecided marks the
     * row incomplete.
     *
     * @param array<array-key, mixed> $node
     * @param list<int|string> $path
     * @param array<string, SchemaBranchRow> $rows
     */
    private static function noteUnion(array $node, string $pointer, mixed $value, array $path, bool $isOas30, array &$rows): void
    {
        if (array_intersect_key($node, self::UNION_STOP_KEYWORDS) !== []) {
            return;
        }
        // OpenAPI 3.0 `nullable` next to no `type` lets null through as one more branch, not a declared one
        $skipsNull = $isOas30 && ($node['nullable'] ?? null) === true && !is_string($node['type'] ?? null);
        if ($skipsNull && $value === null) {
            return;
        }
        foreach ([self::KIND_ONE_OF, self::KIND_ANY_OF] as $kind) {
            $at = $pointer . '/' . $kind;
            if (!array_key_exists($at, self::$unions)) {
                self::$unions[$at] = self::union($node[$kind] ?? null, $isOas30 ? null : $pointer, $skipsNull);
            }
            $union = self::$unions[$at];
            if ($union === null) {
                continue;
            }
            $match = self::matched($union, $at, $value);
            if ($match === null) {
                continue;
            }
            $rows[$at] ??= ['kind' => $kind, 'outcomes' => []];
            if ($match === false) {
                $rows[$at]['incomplete'] = true;

                continue;
            }
            $rows[$at]['outcomes'][(string) $match] = true;
            self::$unions[$at][3] ??= $path;
        }
    }

    /**
     * The branches of a union whose each branch validates alone as it does in
     * the whole schema, with the `$schema` in effect at `$pointer` (null in
     * OpenAPI 3.0, which has none); null when there is nothing to record.
     *
     * @return null|array{list<mixed>, null|string, bool, null, int}
     */
    private static function union(mixed $branches, ?string $pointer, bool $skipsNull): ?array
    {
        if (!is_array($branches) || count($branches) < 2 || !array_is_list($branches)) {
            return null;
        }
        $probes = 0;
        foreach ($branches as $branch) {
            if (!is_bool($branch) && (!is_array($branch) || self::refersOutside($branch))) {
                return null;
            }
            $probes += is_array($branch) ? 1 : 0;
        }

        // a branch converted alone would otherwise fall back to the default dialect
        $dialect = null;
        foreach ($pointer === null ? [] : self::way($pointer) as $node) {
            if (is_string($node['$schema'] ?? null)) {
                $dialect = $node['$schema'];
            }
        }

        return [$branches, $dialect, $skipsNull, null, $probes];
    }

    /**
     * The nodes from the root to `$pointer`, that one included, each recursive
     * reference replaced by what it stands for.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function way(string $pointer): array
    {
        $way = [RecursiveSchema::unfold(self::$root)];
        foreach ($pointer === '' ? [] : explode('/', substr($pointer, 1)) as $i => $segment) {
            /** @var array<array-key, mixed> $node the walk came this way */
            $node = $way[$i][str_replace(['~1', '~0'], ['/', '~'], $segment)];
            $way[] = RecursiveSchema::unfold($node);
        }

        return $way;
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private static function refersOutside(array $schema): bool
    {
        if (array_intersect_key($schema, self::BRANCH_STOP_KEYWORDS) !== []) {
            return true;
        }
        foreach ($schema as $child) {
            if (is_array($child) && self::refersOutside($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The index of the one branch `$value` matches; null when it matches none
     * or several, false when the probe budget ran out or a probe threw. One
     * probe per schema branch is charged up front, even when a second match
     * ends the search early.
     *
     * @param array{list<mixed>, null|string, bool, null|list<int|string>, int} $union
     * @param bool $charged whether the caller already charged the probes
     */
    private static function matched(array $union, string $pointer, mixed $value, bool $charged = false): null|false|int
    {
        if (!$charged && !self::charge($union[4])) {
            return false;
        }
        [$branches, $dialect] = $union;
        $match = null;
        foreach ($branches as $index => $branch) {
            if (is_array($branch)) {
                if ($dialect !== null && !isset($branch['$schema'])) {
                    $branch['$schema'] = $dialect;
                }

                if (self::$acceptsBranch === null) {
                    return false;
                }

                try {
                    $branch = (self::$acceptsBranch)($pointer . '/' . $index, $branch, $value);
                } catch (Throwable) {
                    return false;
                }
            }
            if ($branch === true) {
                if ($match !== null) {
                    return null;
                }
                $match = $index;
            }
        }

        return $match;
    }

    /**
     * Take `$probes` from {@see self::PROBE_BUDGET}; false, taking nothing,
     * when fewer are left or there is no branch validation to spend them on.
     */
    private static function charge(int $probes): bool
    {
        if ($probes === 0) {
            return true;
        }
        if (self::$acceptsBranch === null || self::$probes < $probes) {
            return false;
        }
        self::$probes -= $probes;

        return true;
    }

    /**
     * @param array<string, SchemaBranchRow> $rows
     * @param array<string, array{list<int|string>, null|string, mixed}> $firsts
     * @param array{list<int|string>, null|string, mixed} $instance
     */
    private static function note(array &$rows, array &$firsts, string $pointer, string $kind, string $token, array $instance): void
    {
        $rows[$pointer] ??= ['kind' => $kind, 'outcomes' => []];
        $rows[$pointer]['outcomes'][$token] = true;
        $firsts[$pointer] ??= $instance;
    }

    /**
     * Object location pointer => its schema node, the path of the first later
     * object whose keys differ from the first object's, and whether that
     * object is at its `maxProperties`, decided once rather than per property.
     *
     * @param array<string, array{array<array-key, mixed>, list<list<int|string>>}> $objects
     *
     * @return array<string, array{array<array-key, mixed>, list<int|string>, bool}>
     */
    private static function retryObjects(mixed $body, array $objects): array
    {
        $retryAt = [];
        foreach ($objects as $pointer => [$node, $paths]) {
            if (!isset($paths[1])) {
                continue;
            }
            $keys = self::keysOf(self::objectAt($body, $paths[0]));
            for ($i = 1; isset($paths[$i]); $i++) {
                $object = self::objectAt($body, $paths[$i]);
                $later = self::keysOf($object);
                if ($object !== null && $later !== $keys) {
                    $retryAt[$pointer] = [$node, $paths[$i], isset($node['maxProperties']) && count($later) === SchemaCount::normalize($node['maxProperties'])];

                    break;
                }
            }
        }

        return $retryAt;
    }

    /**
     * @param list<int|string> $path a path the walk reached an object at
     */
    private static function objectAt(mixed $body, array $path): ?stdClass
    {
        foreach ($path as $segment) {
            $body = match (true) {
                $body instanceof stdClass => $body->{$segment} ?? null,
                is_array($body) => $body[$segment] ?? null,
                default => null,
            };
        }

        return $body instanceof stdClass ? $body : null;
    }

    /**
     * The property names of `$object`, sorted so key order does not count.
     *
     * @return list<int|string>
     */
    private static function keysOf(?stdClass $object): array
    {
        $keys = $object === null ? [] : array_keys(get_object_vars($object));
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Whether a copy of `$body`, changed at `$path` to show `$outcome`, is
     * accepted. Each try changes a fresh copy. A throw proves nothing.
     *
     * @param list<int|string> $path
     * @param list<mixed> $candidates values to try for a new property or element
     */
    private static function proves(Closure $accepts, mixed $body, array $path, ?string $name, string $outcome, array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            try {
                if ($accepts(self::changed($body, $path, $name, $outcome, $candidate))) {
                    return true;
                }
            } catch (Throwable) {
                // e.g. a keyword opis parses only when a value first reaches it
            }
        }

        return false;
    }

    /**
     * A copy of `$body` changed at `$path`: to show `$outcome` there, or,
     * when `$outcome` is null, with the value at `$path` replaced by `$candidate`.
     *
     * @param list<int|string> $path
     */
    private static function changed(mixed $body, array $path, ?string $name, ?string $outcome, mixed $candidate): mixed
    {
        $copy = ObjectConverter::convert($body);
        $target = &$copy;
        foreach ($path as $segment) {
            if ($target instanceof stdClass) {
                $target = &$target->{$segment};
            } else {
                /** @var array<array-key, mixed> $target */
                $target = &$target[$segment];
            }
        }
        if ($outcome === null) {
            $target = $candidate;
        } elseif ($name !== null && $target instanceof stdClass) {
            if ($outcome === self::PRESENT) {
                $target->{$name} = $candidate;
            } else {
                unset($target->{$name});
            }
        } else {
            $target = $outcome === self::NON_EMPTY ? [$candidate] : [];
        }
        unset($target);

        return $copy;
    }

    /**
     * The distinct declared values of an `enum`, keyed by the JSON text of
     * the first declaration of each, as opis compares them (`1` equals `1.0`,
     * `-0.0` equals `0`). False when there is nothing to record: not a
     * non-empty list, or two values that share a text.
     *
     * @return array{array<array-key, mixed>, array<string, list<string>>}|false token => value, and
     *                                                                           {@see self::bucket()} => tokens
     */
    private static function members(mixed $enum): array|false
    {
        if (!is_array($enum) || $enum === [] || !array_is_list($enum)) {
            return false;
        }
        $members = [[], []];
        foreach ($enum as $declared) {
            $value = ObjectConverter::convert($declared);
            if (self::tokenOf($members, $value) !== null) {
                continue;
            }
            $token = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($token === false || array_key_exists($token, $members[0])) {
                return false;
            }
            $members[0][$token] = $value;
            $members[1][self::bucket($value)][] = $token;
        }

        return $members;
    }

    /**
     * The token of the member equal to `$value`, or null.
     *
     * @param array{array<array-key, mixed>, array<string, list<string>>} $members
     */
    private static function tokenOf(array $members, mixed $value): ?string
    {
        if (is_string($value)) {
            // a string equals only the identical string
            return $members[1]['s' . $value][0] ?? null;
        }
        foreach ($members[1][self::bucket($value)] ?? [] as $token) {
            if (Helper::equals($members[0][$token], $value)) {
                return $token;
            }
        }

        return null;
    }

    /**
     * A key that values opis holds equal always share, so a lookup scans one
     * bucket instead of every member. Numbers go by their float value, which
     * is what `==` compares an int with (`1` and `1.0`, `-0.0` and `0`); two
     * large ints that share a float are told apart by the scan. Arrays and
     * objects share one bucket.
     */
    private static function bucket(mixed $value): string
    {
        return match (true) {
            is_string($value) => 's' . $value,
            is_int($value), is_float($value) => 'n' . sprintf('%.17g', (float) $value + 0.0),
            is_bool($value) => $value ? 't' : 'f',
            $value === null => 'z',
            default => 'c',
        };
    }

    /**
     * At most two values to try for a new property or element: the first of
     * `const`, `enum[0]`, `default` or `example` the schema declares, then
     * the zero value of its first non-null `type` (`null` without one), or
     * for a string the {@see self::FORMAT_SAMPLES} value of its `format`.
     *
     * The zero value is tried only when every keyword of the schema is one
     * it cannot fail ({@see self::ZERO_SAFE}, `x-` extensions), and a format
     * sample only when it fits `maxLength`. A proof that fails is retried on
     * every response, and validates the whole body each time; `pattern`,
     * `minimum`, `required` and the like would make it fail for good.
     * Skipping a candidate can only leave a location unjudged.
     *
     * @return list<mixed>
     */
    private static function candidates(mixed $schema): array
    {
        if (!is_array($schema)) {
            return $schema === false ? [] : [null];
        }
        if (isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            $schema = RecursiveSchema::unfold($schema);
        }
        $candidates = [];
        foreach (['const', 'enum', 'default', 'example'] as $keyword) {
            if (!array_key_exists($keyword, $schema)) {
                continue;
            }
            $value = $schema[$keyword];
            if ($keyword === 'enum') {
                if (!is_array($value) || $value === [] || !array_is_list($value)) {
                    continue;
                }
                $value = $value[0];
            }
            $candidates[] = ObjectConverter::convert($value);
            break;
        }

        foreach ($schema as $keyword => $_) {
            if (!isset(self::ZERO_SAFE[$keyword]) && !str_starts_with((string) $keyword, 'x-')) {
                return $candidates;
            }
        }

        $type = $schema['type'] ?? null;
        $zero = null;
        foreach (is_array($type) ? $type : [$type] as $name) {
            if ($name !== 'null') {
                $zero = match ($name) {
                    'string' => '',
                    'integer', 'number' => 0,
                    'boolean' => false,
                    'array' => [],
                    'object' => new stdClass(),
                    default => null,
                };
                break;
            }
        }
        if ($zero === '' && is_string($schema['format'] ?? null) && isset(self::FORMAT_SAMPLES[$schema['format']])) {
            $zero = self::FORMAT_SAMPLES[$schema['format']];
            $maxLength = SchemaCount::normalize($schema['maxLength'] ?? null);
            if (is_int($maxLength) && $maxLength < strlen($zero)) {
                return $candidates;
            }
        }
        if ($candidates === [] || $candidates[0] !== $zero) {
            $candidates[] = $zero;
        }

        return $candidates;
    }

    /**
     * The location of a nullable declaration whose both sides the schema
     * allows, or null. OpenAPI 3.0: `nullable: true` next to a non-null
     * `type`; 3.1+: a `type` list holding "null" and another type.
     *
     * @param array<array-key, mixed> $node
     */
    private static function nullablePointer(array $node, string $pointer, bool $isOas30): ?string
    {
        $type = $node['type'] ?? null;
        if ($isOas30) {
            return ($node['nullable'] ?? null) === true && is_string($type) && $type !== 'null'
                ? $pointer . '/nullable'
                : null;
        }

        return is_array($type) && in_array('null', $type, true) && array_diff($type, ['null']) !== []
            ? $pointer . '/type'
            : null;
    }
}
