<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use Closure;
use stdClass;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Studio\Gesso\Validation\Support\TypeCoercer;
use Throwable;

use function array_diff;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function property_exists;
use function str_starts_with;

/**
 * Walks one validated response body against its media-type schema and
 * records which side of each schema location the body took (issue #742):
 * `nullable` (null or not), `array` (empty or not, issue #857) and
 * `property` (an optional property present or absent, issue #857).
 *
 * The walk follows plain `properties` and homogeneous `items` only, and stops
 * at any node that carries a keyword which can make one side impossible
 * (combiners, `enum`, `const`, `discriminator`, …): there, "never null" could
 * be a property of the schema rather than a gap in the tests.
 *
 * An `array` or `property` row lists only outcomes proven possible: the one
 * the body showed, and the other one only when a copy of the body changed to
 * show it passed the same whole-body validation (`$accepts`). No keyword
 * reasoning adds an outcome, so a row with one outcome is reached but not
 * judged. Only the first instance of a location in a body is tried.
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
        'enum' => true, 'const' => true, 'discriminator' => true, '$ref' => true, '$dynamicRef' => true, '$recursiveRef' => true,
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
        'unevaluatedProperties' => true, 'dependentRequired' => true,
    ];

    private function __construct() {}

    /**
     * @param mixed $body the value the validator accepted: objects as `stdClass`, lists as arrays
     * @param array<array-key, mixed> $schema the `$ref`-inlined media-type schema
     * @param null|Closure(mixed): bool $accepts whole-body validation of a changed copy; null proves nothing
     * @param array<string, SchemaBranchRow> $known rows already held for this response: an outcome
     *                                              they hold is not proven again
     *
     * @return array<string, SchemaBranchRow> schema pointer => row
     */
    public static function observe(mixed $body, array $schema, OpenApiVersion $version, ?Closure $accepts = null, array $known = []): array
    {
        $rows = [];
        $firsts = [];
        self::visit($schema, '', $body, [], $version === OpenApiVersion::V3_0, $rows, $firsts);

        if ($accepts !== null) {
            foreach ($firsts as $pointer => [$path, $name, $child]) {
                if (count($rows[$pointer]['outcomes']) !== 1) {
                    continue;
                }
                $other = self::OTHER[(string) array_key_first($rows[$pointer]['outcomes'])];
                if (!isset($known[$pointer]['outcomes'][$other]) && self::proves($accepts, $body, $path, $name, $other, $child)) {
                    $rows[$pointer]['outcomes'][$other] = false;
                }
            }
        }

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
            $required = [];
            foreach (is_array($node['required'] ?? null) ? $node['required'] : [] as $name) {
                if (is_string($name)) {
                    $required[$name] = true;
                }
            }
            foreach ($node['properties'] as $name => $child) {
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
     * Whether a copy of `$body`, changed at `$path` to show `$outcome`, is
     * accepted. Each try gets a fresh copy: opis writes `default` values into
     * what it validates. A throw proves nothing.
     *
     * @param list<int|string> $path
     */
    private static function proves(Closure $accepts, mixed $body, array $path, ?string $name, string $outcome, mixed $child): bool
    {
        $candidates = $outcome === self::PRESENT || $outcome === self::NON_EMPTY ? self::candidates($child) : [null];
        foreach ($candidates as $candidate) {
            $copy = ObjectConverter::detachedCopy($body);
            $target = &$copy;
            foreach ($path as $segment) {
                if ($target instanceof stdClass) {
                    $target = &$target->{$segment};
                } else {
                    /** @var array<array-key, mixed> $target */
                    $target = &$target[$segment];
                }
            }
            if ($name !== null && $target instanceof stdClass) {
                if ($outcome === self::PRESENT) {
                    $target->{$name} = $candidate;
                } else {
                    unset($target->{$name});
                }
            } else {
                $target = $outcome === self::NON_EMPTY ? [$candidate] : [];
            }
            unset($target);

            try {
                if ($accepts($copy)) {
                    return true;
                }
            } catch (Throwable) {
                // e.g. a keyword opis parses only when a value first reaches it
            }
        }

        return false;
    }

    /**
     * At most two values to try for a new property or element: the first of
     * `const`, `enum[0]`, `default` or `example` the schema declares, then
     * the zero value of its first non-null `type` (`null` without one).
     *
     * The zero value is tried only when every keyword of the schema is one
     * it cannot fail ({@see self::ZERO_SAFE}, `x-` extensions). A proof that
     * fails is retried on every response, and validates the whole body each
     * time; `format`, `minimum`, `required` and the like would make it fail
     * for good. Skipping a candidate can only leave a location unjudged.
     *
     * @return list<mixed>
     */
    private static function candidates(mixed $schema): array
    {
        if (!is_array($schema)) {
            return $schema === false ? [] : [null];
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
            $candidates[] = self::typed($value, $schema);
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
        if ($candidates === [] || $candidates[0] !== $zero) {
            $candidates[] = $zero;
        }

        return $candidates;
    }

    /**
     * A declared value with its JSON types back: the spec loader hands an
     * `{}` inside it over as `[]`. Read against the schema the way the body
     * validator reads a legacy root `[]` ({@see TypeCoercer::acceptsObject()}).
     */
    private static function typed(mixed $value, mixed $schema): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $schema = is_array($schema) ? $schema : [];
        if ($value === [] ? !TypeCoercer::acceptsObject($schema) : array_is_list($value)) {
            $items = $schema['items'] ?? null;
            $prefix = is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [];
            foreach ($value as $index => $element) {
                $value[$index] = self::typed($element, $prefix[$index] ?? $items);
            }

            return $value;
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $object = new stdClass();
        foreach ($value as $key => $element) {
            $object->{$key} = self::typed($element, $properties[$key] ?? $schema['additionalProperties'] ?? null);
        }

        return $object;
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
