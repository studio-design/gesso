<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const SORT_STRING;

use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Stubs\StubGenerator;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Throwable;
use UnexpectedValueException;

use function array_count_values;
use function array_diff;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function floor;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function preg_match;
use function preg_split;
use function serialize;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function ucfirst;
use function var_export;

/**
 * PHPStan `typeAliases` for a spec's component schemas and JSON response
 * bodies (issue #738). A schema is mapped only when its structure has an exact
 * PHPStan type; anything else is reported as not generated, never widened,
 * so an alias can be trusted to reject what the spec rejects structurally.
 *
 * @phpstan-type Alias array{name: string, type: string, comment: null|string}
 * @phpstan-type NotGenerated array{source: string, reason: string}
 * @phpstan-type Entry array{source: string, name: string, comment: null|string, pointer: string, component: null|string, schema: mixed, reason: null|string}
 *
 * @internal Implementation of `gesso phpstan:aliases`; its output is the supported surface.
 */
final class PhpstanTypeAliases
{
    /** Keywords whose structure the alias carries. */
    private const STRUCTURAL = ['type', 'enum', 'const', 'properties', 'required', 'additionalProperties', 'items', 'allOf', 'anyOf', 'oneOf'];

    /** Value constraints a PHP type cannot express (documented as unproven), and annotations. */
    private const IGNORED = [
        'format', 'pattern', 'minLength', 'maxLength', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum',
        'multipleOf', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties', 'contentEncoding',
        'contentMediaType', 'title', 'description', 'default', '$comment', '$schema', '$id', '$anchor', '$defs',
        'definitions', 'readOnly', 'writeOnly',
    ];

    /** @var array<string, string> serialized converted schema => component name, first in document order */
    private array $index = [];

    /** @var array<string, string> component name => alias name */
    private array $names = [];

    /** @var array<string, mixed> component name => converted schema */
    private array $schemas = [];

    /** @var array<string, array{reason: string}|array{type: string}> */
    private array $rendered = [];

    private function __construct() {}

    /**
     * @param array<string, mixed> $spec resolved by OpenApiSpecLoader
     *
     * @return array{aliases: list<Alias>, not_generated: list<NotGenerated>}
     */
    public static function generate(array $spec, string $prefix): array
    {
        $version = OpenApiVersion::fromSpec($spec);
        $dialect = OpenApiSchemaDialect::fromSpec($spec, $version);
        $discriminator = new DiscriminatorContext($spec, true);
        $convert = static function (mixed $schema) use ($version, $dialect, $discriminator): array {
            if (is_bool($schema)) {
                return $schema ? ['schema' => true, 'reason' => null] : ['schema' => null, 'reason' => 'false schema'];
            }
            if (!is_array($schema)) {
                return ['schema' => null, 'reason' => 'not a schema'];
            }

            // Converting a recursive schema only to reject it costs a copy of
            // every definition it reaches.
            $recursive = RecursiveSchema::in($schema);
            if ($recursive !== null) {
                return ['schema' => null, 'reason' => 'recursive schema at ' . $recursive];
            }

            try {
                /** @var array<string, mixed> $schema */
                $converted = OpenApiSchemaConverter::convert($schema, $version, SchemaContext::Response, $discriminator, $dialect);
            } catch (Throwable $e) {
                return ['schema' => null, 'reason' => 'conversion failed: ' . $e->getMessage()];
            }
            unset($converted['$schema']);

            // A nested `{}` converts to `true`; the root has to match it.
            return ['schema' => $converted === [] ? true : $converted, 'reason' => null];
        };

        /** @var list<Entry> $entries */
        $entries = [];
        $components = $spec['components']['schemas'] ?? null;
        foreach (is_array($components) ? $components : [] as $name => $schema) {
            $name = (string) $name;
            $entries[] = [
                'source' => 'components.schemas.' . $name,
                'name' => $prefix . self::pascal($name),
                'comment' => null,
                'pointer' => '#/components/schemas/' . OpenApiRefResolver::escapePointerSegment($name),
                'component' => $name,
            ] + $convert($schema);
        }
        foreach (self::responses($spec) as $response) {
            $entries[] = [
                'source' => $response['source'],
                'name' => $prefix . $response['name'],
                'comment' => $response['source'],
                'pointer' => $response['pointer'],
                'component' => null,
            ] + ($response['reason'] !== null ? ['schema' => null, 'reason' => $response['reason']] : $convert($response['schema']));
        }

        // Every entry claims its name, generated or not: an alias must not
        // change meaning when a sibling it collides with starts generating.
        $counts = array_count_values(array_map(static fn(array $entry): string => $entry['name'], $entries));
        $self = new self();
        foreach ($entries as $i => $entry) {
            if ($counts[$entry['name']] > 1) {
                $others = [];
                foreach ($entries as $j => $other) {
                    if ($j !== $i && $other['name'] === $entry['name']) {
                        $others[] = $other['source'];
                    }
                }
                $entries[$i]['reason'] = sprintf('alias name %s is also produced by %s', $entry['name'], implode(', ', $others));

                continue;
            }
            if ($entry['component'] !== null && $entry['reason'] === null) {
                $self->names[$entry['component']] = $entry['name'];
                $self->schemas[$entry['component']] = $entry['schema'];
                $self->index[serialize($entry['schema'])] ??= $entry['component'];
            }
        }

        $aliases = [];
        $notGenerated = [];
        foreach ($entries as $entry) {
            if ($entry['reason'] !== null) {
                $notGenerated[] = ['source' => $entry['source'], 'reason' => $entry['reason']];

                continue;
            }
            $result = $entry['component'] !== null
                ? $self->component($entry['component'])
                : $self->attempt($entry['schema'], $entry['pointer'], null);
            if (isset($result['reason'])) {
                $notGenerated[] = ['source' => $entry['source'], 'reason' => $result['reason']];

                continue;
            }
            $aliases[] = ['name' => $entry['name'], 'type' => $result['type'], 'comment' => $entry['comment']];
        }

        return ['aliases' => $aliases, 'not_generated' => $notGenerated];
    }

    /**
     * The JSON response bodies an alias is derived for, in document order.
     * Each (operation, status) whose content declares a schema yields one
     * entry: its schema, or the reason none can be chosen.
     *
     * @param array<string, mixed> $spec
     *
     * @return list<array{source: string, name: string, pointer: string, schema: mixed, reason: null|string}>
     */
    private static function responses(array $spec): array
    {
        $entries = [];
        $paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];
        foreach ($paths as $path => $pathItem) {
            if (!is_array($pathItem)) {
                continue;
            }
            $path = (string) $path;
            foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                $operation = $declared['operation'];
                $method = $declared['method'];
                if (!is_array($operation)) {
                    continue;
                }
                $operationPointer = '#/paths/' . OpenApiRefResolver::escapePointerSegment($path) . '/'
                    . (str_starts_with($declared['location'], 'additionalOperations[')
                        ? 'additionalOperations/' . OpenApiRefResolver::escapePointerSegment($method)
                        : $declared['location']);
                $operationName = is_string($operation['operationId'] ?? null) && $operation['operationId'] !== ''
                    ? self::pascal($operation['operationId'])
                    : self::pascal(strtolower($method)) . self::pascal($path);

                foreach (is_array($operation['responses'] ?? null) ? $operation['responses'] : [] as $status => $response) {
                    $status = (string) $status;
                    if (!StubGenerator::isStatusKey($status) || !is_array($response) || !is_array($response['content'] ?? null)) {
                        continue;
                    }
                    $schemas = [];
                    foreach ($response['content'] as $contentType => $media) {
                        if (is_array($media) && array_key_exists('schema', $media)) {
                            $schemas[(string) $contentType] = $media['schema'];
                        }
                    }
                    if ($schemas === []) {
                        continue;
                    }

                    // A JSON key without a schema accepts any body, which an alias of a sibling's schema would not.
                    $json = [];
                    foreach (ContentTypeMatcher::findJsonContentTypes($response['content']) as $contentType) {
                        $json[$contentType] = array_key_exists($contentType, $schemas) ? $schemas[$contentType] : true;
                    }
                    $source = sprintf('%s %s %s', $method, $path, $status);
                    $entry = [
                        'name' => $operationName . ($status === 'default' ? 'Default' : strtoupper($status)),
                        'pointer' => '',
                        'schema' => null,
                        'reason' => null,
                    ];
                    $declaresJsonSchema = array_intersect_key($json, $schemas) !== [];
                    if (!$declaresJsonSchema) {
                        $entries[] = ['source' => $source, 'reason' => 'not-json (' . implode(', ', array_keys($schemas)) . ')'] + $entry;

                        continue;
                    }
                    if (count(array_unique(array_map(serialize(...), $json))) > 1) {
                        $entries[] = ['source' => $source, 'reason' => 'multiple-json-schemas (' . implode(', ', array_keys($json)) . ')'] + $entry;

                        continue;
                    }
                    $contentType = array_keys($json)[0];
                    $entries[] = [
                        'source' => $source . ' ' . $contentType,
                        'pointer' => $operationPointer . '/responses/' . OpenApiRefResolver::escapePointerSegment($status)
                            . '/content/' . OpenApiRefResolver::escapePointerSegment($contentType) . '/schema',
                        'schema' => $json[$contentType],
                    ] + $entry;
                }
            }
        }

        return $entries;
    }

    /** `[^A-Za-z0-9]+` splits words; each is capitalised and keeps its inner case, as stub class names do. */
    private static function pascal(string $value): string
    {
        $name = '';
        foreach (preg_split('/[^A-Za-z0-9]+/', $value) ?: [] as $word) {
            $name .= ucfirst($word);
        }

        return $name;
    }

    /**
     * The values of `enum` / `const` that `type` admits, as a literal union.
     *
     * @param array<array-key, mixed> $schema
     * @param null|array<array-key, mixed> $types
     */
    private static function literals(array $schema, ?array $types, string $pointer): string
    {
        $values = array_key_exists('const', $schema) ? [$schema['const']] : $schema['enum'];
        if (!is_array($values) || !array_is_list($values)) {
            throw new UnexpectedValueException('malformed enum at ' . $pointer);
        }
        if (array_key_exists('const', $schema) && array_key_exists('enum', $schema)) {
            $values = is_array($schema['enum']) && in_array($schema['const'], $schema['enum'], true) ? $values : [];
        }
        $admits = static fn(string $type): bool => $types === null || in_array($type, $types, true);

        $literals = [];
        foreach ($values as $value) {
            $literal = match (true) {
                is_array($value) => throw new UnexpectedValueException('enum value that is an array or object at ' . $pointer),
                $value === null => $admits('null') ? 'null' : null,
                is_bool($value) => $admits('boolean') ? ($value ? 'true' : 'false') : null,
                is_int($value) => $admits('integer') || $admits('number') ? (string) $value : null,
                is_float($value) => $admits('number')
                    ? var_export($value, true)
                    : ($admits('integer') && floor($value) === $value ? (string) (int) $value : null),
                is_string($value) => $admits('string') ? self::quote($value, $pointer, 'enum value') : null,
                default => null,
            };
            if ($literal !== null) {
                $literals[$literal] = true;
            }
        }
        if ($literals === []) {
            throw new UnexpectedValueException('enum with no value of the declared type at ' . $pointer);
        }

        return implode('|', array_keys($literals));
    }

    /** PHPStan reads a quoted decimal key as the integer key PHP would store. */
    private static function key(string $name, string $pointer): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 ? $name : self::quote($name, $pointer, 'property name');
    }

    private static function quote(string $value, string $pointer, string $what): string
    {
        // A control character cannot be written into a single-line neon string.
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new UnexpectedValueException(sprintf('%s with a control character at %s', $what, $pointer));
        }

        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    private static function isNullOnly(mixed $schema): bool
    {
        return is_array($schema) &&
            in_array($schema['type'] ?? null, ['null', ['null']], true) &&
            count(array_intersect_key($schema, array_flip(self::STRUCTURAL))) === 1;
    }

    /** Conservative: true unless the schema plainly rejects null. */
    private static function mayBeNull(mixed $schema): bool
    {
        if (!is_array($schema)) {
            return $schema !== false;
        }
        $types = array_key_exists('type', $schema) ? (array) $schema['type'] : null;
        if (array_key_exists('const', $schema) || array_key_exists('enum', $schema)) {
            $values = array_key_exists('const', $schema) ? [$schema['const']] : (array) $schema['enum'];

            return in_array(null, $values, true) && ($types === null || in_array('null', $types, true));
        }
        if ($types !== null) {
            return in_array('null', $types, true);
        }
        if (is_array($schema['allOf'] ?? null) && $schema['allOf'] !== []) {
            // Every branch must accept null for the conjunction to.
            return array_filter($schema['allOf'], static fn(mixed $branch): bool => !self::mayBeNull($branch)) === [];
        }

        return true;
    }

    /**
     * The structural keywords of `$schema`, after rejecting any keyword whose meaning an alias would drop.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    private static function structural(array $schema, string $pointer): array
    {
        foreach (array_keys($schema) as $keyword) {
            $keyword = (string) $keyword;
            if (!in_array($keyword, self::STRUCTURAL, true) && !in_array($keyword, self::IGNORED, true) && !str_starts_with($keyword, 'x-')) {
                throw new UnexpectedValueException(sprintf('unsupported keyword "%s" at %s', $keyword, $pointer));
            }
        }

        return array_intersect_key($schema, array_flip(self::STRUCTURAL));
    }

    /**
     * One open object schema equal to the conjunction of `$branches`. Only open
     * objects whose shared property names carry the same schema merge exactly:
     * a closed branch forbids the others' keys, and differing schemas for one
     * key would need an intersection type.
     *
     * @param list<mixed> $branches
     *
     * @return array{array<string, mixed>, string, array<array-key, string>} arguments for objectType()
     */
    private static function mergeAllOf(array $branches, string $pointer): array
    {
        $properties = [];
        $origins = [];
        $required = [];
        foreach ($branches as $i => $branch) {
            $branchPointer = $pointer . '/allOf/' . $i;
            $structural = is_array($branch) ? self::structural($branch, $branchPointer) : [];
            $open = in_array($structural['type'] ?? null, ['object', ['object']], true) &&
                (!array_key_exists('additionalProperties', $structural) || $structural['additionalProperties'] === true) &&
                array_diff(array_keys($structural), ['type', 'properties', 'required', 'additionalProperties']) === [];
            if (!$open) {
                throw new UnexpectedValueException('allOf branch that is not an open object at ' . $branchPointer);
            }
            $branchProperties = $structural['properties'] ?? [];
            $branchRequired = $structural['required'] ?? [];
            if (!is_array($branchProperties) || !is_array($branchRequired) || !array_is_list($branchRequired) || array_filter($branchRequired, is_string(...)) !== $branchRequired) {
                throw new UnexpectedValueException('malformed object at ' . $branchPointer);
            }
            foreach ($branchProperties as $name => $property) {
                if (array_key_exists($name, $properties) && $properties[$name] !== $property) {
                    throw new UnexpectedValueException(sprintf(
                        'allOf branches give property "%s" different schemas at %s/properties/%s',
                        $name,
                        $branchPointer,
                        OpenApiRefResolver::escapePointerSegment((string) $name),
                    ));
                }
                $properties[$name] = $property;
                $origins[$name] ??= $branchPointer;
            }
            $required = [...$required, ...$branchRequired];
        }

        return [['type' => 'object', 'properties' => $properties, 'required' => array_values(array_unique($required, SORT_STRING))], $pointer, $origins];
    }

    /** @return array{reason: string}|array{type: string} */
    private function component(string $name): array
    {
        return $this->rendered[$name] ??= $this->attempt(
            $this->schemas[$name],
            '#/components/schemas/' . OpenApiRefResolver::escapePointerSegment($name),
            $name,
        );
    }

    /** @return array{reason: string}|array{type: string} */
    private function attempt(mixed $schema, string $pointer, ?string $self): array
    {
        try {
            return ['type' => $this->type($schema, $pointer, $self)];
        } catch (UnexpectedValueException $e) {
            return ['reason' => $e->getMessage()];
        }
    }

    /**
     * @param null|string $self the component being rendered, which must not alias itself
     *
     * @throws UnexpectedValueException naming what has no exact type, and where
     */
    private function type(mixed $schema, string $pointer, ?string $self = null): string
    {
        if (is_array($schema) || $schema === true) {
            // ponytail: serializes every visited subtree, O(nodes x depth); hash bottom-up if deep specs get slow.
            $match = $this->index[serialize($schema)] ?? null;
            if ($match !== null && $match !== $self) {
                $component = $this->component($match);
                if (isset($component['reason'])) {
                    throw new UnexpectedValueException(sprintf('uses component %s (not generated) at %s', $match, $pointer));
                }

                // A bare builtin reads better inline than behind an alias.
                return preg_match('/^[a-z|]+$/', $component['type']) === 1 ? $component['type'] : $this->names[$match];
            }
        }
        if ($schema === true) {
            return 'mixed';
        }
        if (!is_array($schema)) {
            throw new UnexpectedValueException(($schema === false ? 'false schema' : 'not a schema') . ' at ' . $pointer);
        }

        $structural = self::structural($schema, $pointer);

        if (array_key_exists('allOf', $structural)) {
            $branches = $schema['allOf'];
            if (!is_array($branches) || $branches === [] || !array_is_list($branches) || count($structural) !== 1) {
                throw new UnexpectedValueException('allOf at ' . $pointer);
            }

            return count($branches) === 1
                ? $this->type($branches[0], $pointer . '/allOf/0')
                : $this->objectType(...self::mergeAllOf($branches, $pointer));
        }
        foreach (['oneOf', 'anyOf'] as $combiner) {
            if (!array_key_exists($combiner, $structural)) {
                continue;
            }
            $branches = $schema[$combiner];
            if (!is_array($branches) || $branches === [] || !array_is_list($branches) || count($structural) !== 1) {
                throw new UnexpectedValueException($combiner . ' at ' . $pointer);
            }
            if (count($branches) === 2) {
                foreach ([0, 1] as $i) {
                    if (self::isNullOnly($branches[$i]) && !self::mayBeNull($branches[1 - $i])) {
                        return $this->type($branches[1 - $i], $pointer . '/' . $combiner . '/' . (1 - $i)) . '|null';
                    }
                }
            }
            // oneOf also excludes values matching two branches, which a union cannot say.
            if ($combiner === 'oneOf') {
                throw new UnexpectedValueException('oneOf at ' . $pointer);
            }
            $types = [];
            foreach ($branches as $i => $branch) {
                $types[] = $this->type($branch, $pointer . '/anyOf/' . $i);
            }

            return implode('|', array_unique($types));
        }

        $types = null;
        if (array_key_exists('type', $schema)) {
            $types = is_string($schema['type']) ? [$schema['type']] : $schema['type'];
            if (!is_array($types) || $types === [] || !array_is_list($types)) {
                throw new UnexpectedValueException('malformed type at ' . $pointer);
            }
        }

        if (array_key_exists('enum', $schema) || array_key_exists('const', $schema)) {
            return self::literals($schema, $types, $pointer);
        }

        if ($types === null) {
            foreach (['properties', 'required', 'additionalProperties', 'items'] as $keyword) {
                if (array_key_exists($keyword, $schema)) {
                    throw new UnexpectedValueException(sprintf('untyped-structure at %s (add "type": "object" or "array")', $pointer));
                }
            }

            return 'mixed';
        }

        $parts = [];
        foreach ($types as $type) {
            $parts = [...$parts, ...match ($type) {
                'string' => ['string'],
                'integer' => ['int'],
                'number' => ['int', 'float'],
                'boolean' => ['bool'],
                'null' => ['null'],
                'array' => [$this->listType($schema, $pointer)],
                'object' => [$this->objectType($schema, $pointer)],
                default => throw new UnexpectedValueException(sprintf('unknown type %s at %s', var_export($type, true), $pointer)),
            }];
        }

        return implode('|', array_unique($parts));
    }

    /** @param array<array-key, mixed> $schema */
    private function listType(array $schema, string $pointer): string
    {
        if (!array_key_exists('items', $schema)) {
            return 'list<mixed>';
        }
        if (is_array($schema['items']) && $schema['items'] !== [] && array_is_list($schema['items'])) {
            throw new UnexpectedValueException('tuple items at ' . $pointer . '/items');
        }

        return 'list<' . $this->type($schema['items'], $pointer . '/items') . '>';
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param array<array-key, string> $origins property name => pointer of the schema that declares it, when not `$pointer`
     */
    private function objectType(array $schema, string $pointer, array $origins = []): string
    {
        $properties = $schema['properties'] ?? [];
        $required = $schema['required'] ?? [];
        if (!is_array($properties)) {
            throw new UnexpectedValueException('malformed properties at ' . $pointer);
        }
        if (!is_array($required) || !array_is_list($required) || array_filter($required, is_string(...)) !== $required) {
            throw new UnexpectedValueException('malformed required at ' . $pointer . '/required');
        }
        $additional = array_key_exists('additionalProperties', $schema) ? $schema['additionalProperties'] : true;
        $closed = $additional === false;
        $rest = $closed || $additional === true ? null : $this->type($additional, $pointer . '/additionalProperties');

        $entries = [];
        $declared = [];
        foreach ($properties as $name => $property) {
            $name = (string) $name;
            $declared[$name] = true;
            $propertyPointer = ($origins[$name] ?? $pointer) . '/properties/' . OpenApiRefResolver::escapePointerSegment($name);
            // `false` is a key this response must not carry (writeOnly, or forbidden outright). Only a
            // closed shape can leave it out; `...` would let it back in.
            if ($property === false) {
                if (!$closed) {
                    throw new UnexpectedValueException(sprintf('forbidden property "%s" on an open object at %s', $name, $propertyPointer));
                }
                if (in_array($name, $required, true)) {
                    throw new UnexpectedValueException(sprintf('forbidden property "%s" is required at %s', $name, $propertyPointer));
                }

                continue;
            }
            $entries[] = self::key($name, $propertyPointer) . (in_array($name, $required, true) ? '' : '?')
                . ': ' . $this->type($property, $propertyPointer);
        }
        foreach ($required as $name) {
            if (isset($declared[$name])) {
                continue;
            }
            if ($closed) {
                throw new UnexpectedValueException(sprintf('required property "%s" is not in properties of a closed object at %s', $name, $pointer));
            }
            $declared[$name] = true;
            $entries[] = self::key($name, $pointer . '/required') . ': ' . ($rest ?? 'mixed');
        }

        if ($closed) {
            return 'array{' . implode(', ', $entries) . '}';
        }
        if ($entries === []) {
            return 'array<string, ' . ($rest ?? 'mixed') . '>';
        }

        // A bare `...` admits integer keys too, so a list would pass for a JSON object.
        return 'array{' . implode(', ', $entries) . ', ...<string, ' . ($rest ?? 'mixed') . '>}';
    }
}
