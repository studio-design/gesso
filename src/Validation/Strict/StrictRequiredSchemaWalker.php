<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Strict;

use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiPathItems;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Validation\Support\TypeCoercer;

use function array_filter;
use function array_key_exists;
use function array_key_first;
use function array_push;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function is_array;
use function is_string;
use function str_starts_with;
use function strtolower;
use function strtoupper;

/**
 * Pure helpers for resolving observed `(method, path, status, content-type,
 * pointer)` tuples against an OpenAPI schema's `required` arrays. Shared by
 * {@see StrictRequiredAsserter} (run-level intersection mode) and
 * {@see StrictRequiredPerCallChecker} (per-call warn mode) so both code
 * paths walk the spec the same way.
 *
 * `allOf` is unioned at every level when collecting `required`. `anyOf` /
 * `oneOf` are intentionally NOT walked — they are disjunctions and there is
 * no safe AND-semantic for "required" across them — unless every branch but
 * one only matches `null` (issue #751), which is walked as that branch. The
 * collected `required` at such a node is therefore `[]`, and the descent
 * stop is recorded as a
 * disjunction entry so callers can emit a NOTE rather than misleading drift
 * advice. Map-shaped nodes — `additionalProperties` (schema form or `true`)
 * with no declared `properties` — also stop descent, recorded as map
 * entries so callers skip their dynamically-keyed observations silently
 * (issue #437). See `docs/strict-required.md` "Known limitations" before
 * relying on those constructs.
 *
 * @internal Consumed by the strict-required asserter / per-call checker and by
 *           the rule-parity field lookup, which reuses the nullable-union fold
 *           so both read OpenAPI 3.1 nullable unions the same way.
 */
final class StrictRequiredSchemaWalker
{
    /** Static-only utility — no instances. */
    private function __construct() {}

    /**
     * Split a tracker endpoint key (`"METHOD path"`) back into its parts.
     *
     * Tolerates hand-built keys without a space by treating the whole
     * string as the method and defaulting the path to `/`. Production
     * tracker output always contains a space (see
     * {@see StrictRequiredTracker::recordOn()}) so this fallback is reached
     * only from direct test inputs — surfacing a sensible default keeps
     * unit tests terse without obscuring real malformed keys via a hidden
     * throw.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitEndpointKey(string $endpointKey): array
    {
        $parts = explode(' ', $endpointKey, 2);

        return [strtoupper($parts[0]), $parts[1] ?? '/'];
    }

    /**
     * Split a tracker response key (`"statusKey:contentTypeKey"`) back into
     * its parts.
     *
     * As with {@see self::splitEndpointKey()}, a hand-built key without a
     * colon falls back to `[$key, ANY_CONTENT_TYPE]` — the production
     * tracker always emits the colon form, so this branch is test-only.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitResponseKey(string $responseKey): array
    {
        $parts = explode(':', $responseKey, 2);

        return [$parts[0], $parts[1] ?? StrictRequiredTracker::ANY_CONTENT_TYPE];
    }

    /**
     * Locate the response schema dict for `(method, path, statusKey,
     * contentTypeKey)`. Returns `null` when any segment of the descent does
     * not resolve.
     *
     * @param array<string, mixed> $spec
     *
     * @return null|array<string, mixed>
     */
    public static function resolveResponseSchema(
        array $spec,
        string $method,
        string $path,
        string $statusKey,
        string $contentTypeKey,
    ): ?array {
        if (str_starts_with($path, '#')) {
            // A webhook or callback address (OpenApiPathItem::address()).
            $pathItem = OpenApiPathItems::of($spec)->entries[$path]['pathItem'] ?? null;
            $resolved = $pathItem === null ? null : OpenApiOperationResolver::resolve($pathItem, $method);
            $operation = $resolved !== null && $resolved['found'] ? $resolved['operation'] : null;
        } else {
            $operation = $spec['paths'][$path][strtolower($method)] ?? null;
        }
        if (!is_array($operation)) {
            return null;
        }
        $responses = $operation['responses'] ?? null;
        if (!is_array($responses)) {
            return null;
        }
        $response = $responses[$statusKey] ?? null;
        if (!is_array($response)) {
            return null;
        }
        $content = $response['content'] ?? null;
        if (!is_array($content)) {
            return null;
        }
        $entry = $content[$contentTypeKey] ?? null;
        if (!is_array($entry)) {
            return null;
        }
        $schema = $entry['schema'] ?? null;
        if (!is_array($schema)) {
            return null;
        }

        return $schema;
    }

    /**
     * Descend the response schema and return a {@see StrictRequiredSchemaAnalysis}
     * value object that pairs the walked-required map with the disjunction
     * list. Preferred over {@see self::collectRequiredByPointer()} when
     * downstream code wants the structural "check disjunction first, then
     * look up required" guarantee — call `$analysis->lookup($pointer)` and
     * branch on the union return type.
     *
     * @param array<string, mixed> $schema
     */
    public static function analyse(array $schema): StrictRequiredSchemaAnalysis
    {
        $raw = self::collectRequiredByPointer($schema);

        return new StrictRequiredSchemaAnalysis($raw['walked'], $raw['disjunctions'], $raw['maps'], $raw['recursive']);
    }

    /**
     * Descend the response schema producing four parallel maps:
     *  - `walked`: `pointer => required-keys` for each object node reached.
     *    `allOf` branches are unioned at every level.
     *  - `disjunctions`: pointers where descent stopped because the node is
     *    `anyOf` / `oneOf` (no safe AND-semantic for `required` across
     *    disjunctions). Callers use this to surface observations under
     *    these pointers as NOTE rather than misleading drift advice.
     *  - `maps`: pointers where descent stopped because the node is
     *    map-shaped — `additionalProperties` (schema form or boolean
     *    `true`) with no declared `properties` (issue #437). Observed keys
     *    at or beneath these pointers are data, not shape; callers skip
     *    them silently.
     *  - `recursive`: the schemas at which descent stopped because they
     *    refer to a recursive one, by pointer. A walk without a body would
     *    not end there; {@see StrictRequiredSchemaAnalysis::lookup()} goes on
     *    as far as an observed pointer leads.
     *
     * If the root schema itself is unwalkable, the disjunction list carries
     * an empty-pointer entry meaning "every observation is unwalkable."
     *
     * Production callers should prefer {@see self::analyse()}, which wraps
     * the same data in a {@see StrictRequiredSchemaAnalysis} value object
     * that prevents callers forgetting to consult the disjunction list. This
     * raw-array entry is retained for unit tests that need to inspect the
     * descent output directly without the wrapping abstraction.
     *
     * @param array<string, mixed> $schema
     *
     * @return array{walked: array<string, list<string>>, disjunctions: list<array{pointer: string, reason: string}>, maps: list<string>, recursive: array<string, array<string, mixed>>}
     */
    public static function collectRequiredByPointer(array $schema): array
    {
        $walked = [];
        $disjunctions = [];
        $maps = [];
        $recursive = [];
        $schema = self::unfold($schema);
        $rootShape = self::inferShape($schema);
        if ($rootShape === null) {
            // Root schema is itself unwalkable (anyOf/oneOf/scalar/empty).
            // Use an empty-pointer disjunction so any observed pointer
            // matches; the body could be either object- or array-shaped.
            // For scalar / empty roots `disjunctionReason()` returns null —
            // surface as the literal "unwalkable" so the unwalkable NOTE
            // line stays grep-friendly. In practice this fallback is
            // unreachable from production paths: a scalar / empty *schema*
            // combined with any body that produces pointers is a conformance
            // failure, so the validator's Success-only branch never reaches
            // the per-call checker / tracker for such observations. The
            // fallback exists to preserve the strict `reason: string`
            // contract for any future caller that loads a pre-walked
            // schema directly.
            $disjunctions[] = [
                'pointer' => '',
                'reason' => self::disjunctionReason($schema) ?? 'unwalkable',
            ];

            return ['walked' => $walked, 'disjunctions' => $disjunctions, 'maps' => $maps, 'recursive' => $recursive];
        }
        // Root-array schemas use bare `[*]` for their element pointer
        // (matching the walker's root-list convention); object roots start
        // at `/`.
        $rootPointer = $rootShape === 'array' ? '' : '/';
        self::descendSchema($schema, $rootPointer, $walked, $disjunctions, $maps, $recursive);

        return ['walked' => $walked, 'disjunctions' => $disjunctions, 'maps' => $maps, 'recursive' => $recursive];
    }

    /**
     * Return the disjunction descriptor covering an observed pointer, or
     * `null` if none. An ancestor matches when the observed pointer equals
     * the disjunction's pointer OR descends from it via a `/` or `[`
     * separator boundary. A disjunction with an empty pointer (`""`) marks
     * "root schema is unwalkable" and covers every observation.
     *
     * @param list<array{pointer: string, reason: string}> $disjunctions
     *
     * @return null|array{pointer: string, reason: string}
     */
    public static function findCoveringDisjunction(string $pointer, array $disjunctions): ?array
    {
        foreach ($disjunctions as $d) {
            $dp = $d['pointer'];
            if ($dp === '') {
                return $d;
            }
            if ($pointer === $dp) {
                return $d;
            }
            if (str_starts_with($pointer, $dp . '/') || str_starts_with($pointer, $dp . '[')) {
                return $d;
            }
        }

        return null;
    }

    /**
     * Return the map pointer covering an observed pointer, or `null` if
     * none. Coverage follows the same boundary rules as
     * {@see self::findCoveringDisjunction()} — the observed pointer equals
     * the map pointer or descends from it via a `/` or `[` separator —
     * plus a root special case: a map at `/` (the response root itself is
     * a map) covers every object-root pointer, all of which start with `/`.
     *
     * @param list<string> $maps
     */
    public static function findCoveringMapPointer(string $pointer, array $maps): ?string
    {
        foreach ($maps as $mapPointer) {
            if ($pointer === $mapPointer) {
                return $mapPointer;
            }
            if ($mapPointer === '/') {
                if (str_starts_with($pointer, '/')) {
                    return $mapPointer;
                }

                continue;
            }
            if (str_starts_with($pointer, $mapPointer . '/') || str_starts_with($pointer, $mapPointer . '[')) {
                return $mapPointer;
            }
        }

        return null;
    }

    /**
     * Move an `anyOf` / `oneOf` whose branches all match only `null` but one
     * into `allOf`. An object or array value can only match that one branch,
     * so walking it is as safe as walking the bare schema; this is how
     * OpenAPI 3.1 writes a nullable `$ref` (issue #751).
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function foldNullableUnions(array $schema): array
    {
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $branches = $schema[$keyword] ?? null;
            $only = is_array($branches) ? self::onlyNonNullBranch($branches) : null;
            if ($only === null) {
                continue;
            }
            unset($schema[$keyword]);
            $schema['allOf'] = [...(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : []), $branches[$only]];
        }

        return $schema;
    }

    /**
     * The key of the one union branch that can match something other than
     * `null`, or null when there is no such single branch.
     *
     * @param array<array-key, mixed> $branches
     */
    public static function onlyNonNullBranch(array $branches): null|int|string
    {
        $others = array_filter($branches, static fn(mixed $branch): bool => !self::matchesOnlyNull($branch));
        $only = array_key_first($others);

        return count($others) === 1 && is_array($others[$only]) ? $only : null;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, list<string>> $walked
     * @param list<array{pointer: string, reason: string}> $disjunctions
     * @param list<string> $maps
     * @param array<string, array<string, mixed>> $recursive
     */
    private static function descendSchema(array $schema, string $pointer, array &$walked, array &$disjunctions, array &$maps, array &$recursive): void
    {
        $schema = self::foldNullableUnions($schema);
        if (self::isRecursive($schema)) {
            $recursive[$pointer] = $schema;

            return;
        }
        $type = self::inferShape($schema);
        if ($type === 'object') {
            if (self::isMapShaped($schema)) {
                // The author declared "this object is a map" —
                // `additionalProperties` (schema form or `true`) with no
                // `properties` (issue #437). Its observed keys are data,
                // not shape: do not record a `walked` row (which would
                // diff dynamic keys against `required`), and do not
                // descend (values under dynamic keys stay out of scope).
                $maps[] = $pointer;

                return;
            }
            $walked[$pointer] = self::collectRequiredFromSchema($schema);
            foreach (self::collectPropertyBranches($schema) as $propName => $propSchema) {
                $childPointer = self::appendProperty($pointer, $propName);
                self::descendSchema($propSchema, $childPointer, $walked, $disjunctions, $maps, $recursive);
            }

            return;
        }
        if ($type === 'array') {
            $items = self::collectItemsSchema($schema);
            if ($items !== null) {
                self::descendSchema($items, $pointer . '[*]', $walked, $disjunctions, $maps, $recursive);
            }

            return;
        }
        // type is null — scalar leaf, anyOf / oneOf, or malformed node.
        // For disjunctions specifically, surface the descent stop as a
        // disjunction entry so the caller can emit a NOTE rather than
        // misleading drift advice. Scalar / empty nodes are silently
        // skipped — an observed pointer landing there really is "spec
        // doesn't model this" and surfacing as drift is appropriate.
        $reason = self::disjunctionReason($schema);
        if ($reason !== null) {
            $disjunctions[] = ['pointer' => $pointer, 'reason' => $reason];
        }
    }

    /**
     * Whether the node is a recursive reference, or has one among its `allOf`
     * branches, which apply to the same object.
     *
     * @param array<string, mixed> $schema
     */
    private static function isRecursive(array $schema): bool
    {
        if (isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            return true;
        }
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            if (is_array($branch) && self::isRecursive($branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The node with one level of every recursive reference that applies to
     * this same object. The resolver refuses a cycle among those.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function unfold(array $schema): array
    {
        $schema = self::foldNullableUnions(RecursiveSchema::unfold($schema));
        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $index => $branch) {
            if (is_array($branch) && self::isRecursive($branch)) {
                $schema['allOf'][$index] = self::unfold($branch);
            }
        }

        return $schema;
    }

    private static function matchesOnlyNull(mixed $branch): bool
    {
        return is_array($branch) && (
            ($branch['type'] ?? null) === 'null' ||
            (array_key_exists('const', $branch) && $branch['const'] === null) ||
            ($branch['enum'] ?? null) === [null]
        );
    }

    /**
     * The node's `type`, reading a type array (`[object, "null"]`) as its
     * first non-null entry.
     *
     * @param array<string, mixed> $schema
     */
    private static function declaredType(array $schema): ?string
    {
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            return TypeCoercer::firstPrimitiveType($type);
        }

        return is_string($type) ? $type : null;
    }

    /**
     * Classify a schema node that {@see self::inferShape()} reported as
     * non-descendable. Returns the disjunction kind if applicable (so the
     * caller can emit a NOTE), `null` for scalar / empty leaves (which
     * legitimately do not contribute to `required` semantics).
     *
     * @param array<string, mixed> $schema
     */
    private static function disjunctionReason(array $schema): ?string
    {
        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            return 'anyOf';
        }
        if (isset($schema['oneOf']) && is_array($schema['oneOf'])) {
            return 'oneOf';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return null|'array'|'object'
     */
    private static function inferShape(array $schema): ?string
    {
        $type = self::declaredType($schema);
        if ($type === 'object' || isset($schema['properties'])) {
            return 'object';
        }
        if ($type === 'array' || isset($schema['items'])) {
            return 'array';
        }
        // allOf-only schema with no explicit type: treat as object if any
        // branch declares object-shape. Pragmatic inference matching how
        // most OpenAPI / JSON-Schema validators interpret untyped allOf
        // branches that declare `properties` / `required` / `items`. The
        // spec is technically ambiguous here, but treating dominant intent
        // as the descent rule avoids dropping coverage on otherwise-
        // walkable allOf compositions (e.g. `/orders/{id}` and `/deep` in
        // the test fixture).
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $branch) {
                if (is_array($branch) && (
                    self::declaredType($branch) === 'object' ||
                    isset($branch['properties']) ||
                    isset($branch['required']) ||
                    isset($branch['additionalProperties'])
                )) {
                    return 'object';
                }
                if (is_array($branch) && (
                    self::declaredType($branch) === 'array' || isset($branch['items'])
                )) {
                    return 'array';
                }
            }
        }
        // An `additionalProperties` keyword alone still identifies an
        // object-shaped node (typically a map with `type` omitted).
        // Checked after the array branch so a (malformed) node combining
        // `items` with `additionalProperties` keeps its array reading.
        if (isset($schema['additionalProperties'])) {
            return 'object';
        }

        return null;
    }

    /**
     * True when the node describes a dynamically-keyed map: it declares
     * openness via `additionalProperties` (schema form or boolean `true`,
     * directly or in an `allOf` branch) and declares no `properties`
     * anywhere. `additionalProperties: false` closes the object instead —
     * that is a fixed (empty-extension) shape, not a map.
     *
     * @param array<string, mixed> $schema
     */
    private static function isMapShaped(array $schema): bool
    {
        if (self::declaresAnyProperty($schema)) {
            return false;
        }

        return self::declaresOpenAdditionalProperties($schema);
    }

    /**
     * True when the node (or an `allOf` branch) declares at least one
     * property name under `properties`. Deliberately independent of
     * {@see self::collectPropertyBranches()}, which yields only walkable
     * (array-form) subschemas with string keys: JSON Schema 2020-12 /
     * OAS 3.1+ boolean subschemas (`properties: {fixed: true}`) still
     * declare the name, and PHP's decoder coerces valid JSON names like
     * `"0"` to integer keys — both still give the node a fixed shape, so
     * a bare non-empty check is the correct existence test.
     *
     * @param array<string, mixed> $schema
     */
    private static function declaresAnyProperty(array $schema): bool
    {
        $properties = $schema['properties'] ?? null;
        if (is_array($properties) && $properties !== []) {
            return true;
        }
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $branch) {
                if (is_array($branch) && self::declaresAnyProperty($branch)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function declaresOpenAdditionalProperties(array $schema): bool
    {
        $additional = $schema['additionalProperties'] ?? null;
        if ($additional === true || is_array($additional)) {
            return true;
        }
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $branch) {
                if (is_array($branch) && self::declaresOpenAdditionalProperties($branch)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Union of `required` arrays at this schema node, walking `allOf`
     * branches so nested descent inherits AND-semantic `required`
     * composition.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function collectRequiredFromSchema(array $schema): array
    {
        $collected = is_array($schema['required'] ?? null)
            ? array_values(array_filter($schema['required'], is_string(...)))
            : [];
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $branch) {
                if (is_array($branch)) {
                    array_push($collected, ...self::collectRequiredFromSchema($branch));
                }
            }
        }

        return array_values(array_unique($collected));
    }

    /**
     * Yield `propertyName => propertySchema` from this schema node plus any
     * `allOf` branches' properties. Later branches override earlier ones —
     * matches the OpenAPI composition convention.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, array<string, mixed>>
     */
    private static function collectPropertyBranches(array $schema): array
    {
        $out = [];
        $properties = $schema['properties'] ?? null;
        if (is_array($properties)) {
            foreach ($properties as $name => $sub) {
                if (is_string($name) && is_array($sub)) {
                    $out[$name] = $sub;
                }
            }
        }
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                $out = [...$out, ...self::collectPropertyBranches($branch)];
            }
        }

        return $out;
    }

    /**
     * Resolve the `items` schema for an array node, looking through `allOf`
     * branches if the direct `items` field is absent.
     *
     * @param array<string, mixed> $schema
     *
     * @return null|array<string, mixed>
     */
    private static function collectItemsSchema(array $schema): ?array
    {
        $items = $schema['items'] ?? null;
        if (is_array($items)) {
            return $items;
        }
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $branch) {
                if (!is_array($branch)) {
                    continue;
                }
                $branchItems = self::collectItemsSchema($branch);
                if ($branchItems !== null) {
                    return $branchItems;
                }
            }
        }

        return null;
    }

    /**
     * Append a property name to a JSON-Pointer-like path using the body
     * walker's escape rules, so spec-side and body-side pointers agree.
     */
    private static function appendProperty(string $pointer, string $propertyName): string
    {
        $escaped = StrictRequiredBodyWalker::escapeProperty($propertyName);

        if ($pointer === '/') {
            return '/' . $escaped;
        }

        return $pointer . '/' . $escaped;
    }
}
