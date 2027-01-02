<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_INT_MAX;

use Closure;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Formats\IriFormats;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Resolvers\FormatResolver;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Schemas\ExceptionSchema;
use Opis\JsonSchema\ValidationContext;
use Opis\JsonSchema\ValidationResult;
use Opis\JsonSchema\Validator;
use stdClass;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\IssueProperties;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\SchemaOrigin;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\Unevaluated\AnnotationSchemaParser;

use function array_filter;
use function array_key_first;
use function array_map;
use function array_pop;
use function array_values;
use function count;
use function hash;
use function implode;
use function is_array;
use function is_object;
use function is_scalar;
use function is_string;
use function json_encode;
use function min;
use function preg_match;
use function preg_replace;
use function property_exists;
use function serialize;
use function sprintf;
use function strlen;

/**
 * @phpstan-type FormattedEntry array{message: string, keyword: string, schema_pointer: ?string, actual: ?string, expected: ?string, origin: ?SchemaOrigin, properties: ?IssueProperties}
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class SchemaValidatorRunner
{
    /**
     * Budget for the schemas the process keeps parsed, across every runner:
     * the summed `serialize()` length of the converted schemas, plus
     * {@see self::SHARED_ENTRY_BYTES} for each.
     *
     * Validators live per test-case instance, so a cache on the runner made
     * every test parse again each schema it touched (issue #723). A parsed
     * schema stays in memory for as long as it is cached, though, and what it
     * retains follows its serialized length rather than the number of
     * schemas: up to 28 times the bytes charged here in the measurements of
     * `docs/benchmarks/shared-schema-cache.md`, which puts a full cache at
     * about 14 MB. Over budget, the least recently used schemas are dropped
     * one at a time and parsed again when they come back; a single schema
     * larger than the budget is still kept while it is the latest one.
     *
     * The default of `validation.schema_cache_kb`; see
     * {@see self::configureSharedBudget()}.
     */
    public const DEFAULT_MAX_SHARED_BYTES = 512 * 1024;

    /** Charged per cached schema on top of its length: a tiny schema still retains about 3.5 KB. */
    private const SHARED_ENTRY_BYTES = 128;

    /**
     * Most schema locations remembered at once; over it, the oldest is
     * forgotten and takes the fingerprint path again. A full
     * {@see self::$shared} holds fewer schemas than this, and a full map
     * retains about 0.9 MB (`docs/benchmarks/schema-location-cache.md`).
     */
    private const MAX_LOCATIONS = 4096;

    /** Longest `actual` / `expected` excerpt, in characters, before it is cut with `…`. */
    private const MAX_EXCERPT = 80;

    /** Most member names one violation carries. */
    private const MAX_PROPERTY_NAMES = 20;

    /**
     * Each entry owns an opis validator that has loaded exactly one schema.
     * Opis can only empty a loader as a whole, and a loader resolves schemas
     * by `$id`: one loader for all schemas could neither drop a single entry
     * nor tell apart two schemas that declare the same `$id`.
     *
     * @var array<string, array{Validator, object, int}> "<resolved maxErrors>:<SHA-256 of the serialized converted schema>" => [validator, canonical schema object, bytes charged], least recently used first
     */
    private static array $shared = [];
    private static int $sharedBytes = 0;
    private static int $maxSharedBytes = self::DEFAULT_MAX_SHARED_BYTES;

    /**
     * Where in a loaded spec a schema sits, to the entry that holds it
     * converted and parsed: a hit skips the conversion, the object conversion
     * and the fingerprint, which together cost more than the lookup they feed
     * (issue #724). Several locations may share one entry.
     *
     * @var array<string, string> "<resolved maxErrors>:<xxh128 of the location>" => key of self::$shared, oldest first
     */
    private static array $locations = [];

    /** Stateless, and the costly part of building an opis validator, so every loader shares it. */
    private static ?SchemaParser $parser = null;
    private readonly int $maxErrors;

    /** @var array<string, true> subschemas {@see self::compile()} has parsed */
    private array $compiled = [];
    private readonly ErrorFormatter $errorFormatter;

    public function __construct(int $maxErrors)
    {
        if ($maxErrors < 0) {
            throw new InvalidArgumentException(
                sprintf('maxErrors must be 0 (unlimited) or a positive integer, got %d.', $maxErrors),
            );
        }

        $this->maxErrors = $maxErrors === 0 ? PHP_INT_MAX : $maxErrors;
        $this->errorFormatter = new ErrorFormatter();
    }

    /**
     * Forget every parsed schema. {@see OpenApiSpecLoader} calls this wherever
     * it drops its cached specs, so a parsed schema never outlives the spec it
     * came from.
     */
    public static function clearShared(): void
    {
        self::$shared = [];
        self::$sharedBytes = 0;
        self::$locations = [];
    }

    /**
     * `validation.schema_cache_kb`: kibibytes of serialized schema the shared
     * cache is charged for. `null` restores the default. A change empties the
     * cache; setting the same value again keeps it, since Laravel applies the
     * setting on every application boot.
     */
    public static function configureSharedBudget(?int $kibibytes): void
    {
        $bytes = $kibibytes === null
            ? self::DEFAULT_MAX_SHARED_BYTES
            : min($kibibytes, PHP_INT_MAX >> 10) << 10;
        if ($bytes !== self::$maxSharedBytes) {
            self::$maxSharedBytes = $bytes;
            self::clearShared();
        }
    }

    /**
     * The opis parser every Gesso validator is built on: runtime validation,
     * `gesso doctor` and explored cases all read schemas through it.
     *
     * The options are opis' own `CompliantValidator` set (issues #921, #938).
     * opis' defaults turn on extensions no other JSON Schema validator reads:
     * `default` written into the data and dropped from `required`, `$filters`,
     * `$slots`, `$pragma`, `$map`, `$globals`, `$vars` templates, `{"$data": …}`
     * values, relative-JSON-pointer `$ref`, and boolean `exclusiveMinimum` /
     * `exclusiveMaximum` in every draft. Off, they are unknown keywords or
     * literal values, as JSON Schema reads them (2020-12 Core §4.3.1); a
     * boolean bound under 2020-12 is a schema error (Validation §6.2.3/6.2.5).
     * OAS 3.0's boolean bounds are rewritten by {@see OpenApiSchemaConverter}
     * before they get here.
     *
     * One deliberate deviation: `keepDependenciesKeyword` stays on, so
     * `dependencies` is still enforced under 2020-12. The converter converts its
     * subschemas in every OAS version, explored cases validate fragments with no `$schema`
     * under the 2020-12 default, and the 2019-09 release notes allow keeping it
     * for compatibility, as the official suite's
     * `optional/dependencies-compatibility.json` expects.
     *
     * `idn-hostname` rejects `""` before opis hands it to `idn_to_ascii()`,
     * which throws a `ValueError` on an empty string (issue #981). A hostname
     * is one or more labels of at least one character (RFC 1034 §3.5, as
     * RFC 1123 §2.1 amends it), so `""` is not one, as `hostname` already
     * answers and the JSON Schema Test Suite's `idn-hostname.json` expects.
     *
     * A JSON body is validated without a copy (issue #1009), so no option that
     * lets opis write to the data, such as `allowDefaults`, may be enabled.
     */
    public static function newParser(): SchemaParser
    {
        $formats = (new FormatResolver())->registerCallable(
            'string',
            'idn-hostname',
            static fn(string $value): bool => $value !== '' && IriFormats::idnHostname($value),
        );

        return new AnnotationSchemaParser(['format' => $formats], [
            'allowFilters' => false,
            'allowMappers' => false,
            'allowTemplates' => false,
            'allowGlobals' => false,
            'allowDefaults' => false,
            'allowSlots' => false,
            'allowKeywordValidators' => false,
            'allowPragmas' => false,
            'allowDataKeyword' => false,
            'allowRelativeJsonPointerInRef' => false,
            'allowExclusiveMinMaxAsBool' => false,
            'keepAdditionalItemsKeyword' => false,
        ]);
    }

    /**
     * Parse every subschema of a converted schema that some value could
     * reach, as validation would. opis parses a subschema only when a value
     * first reaches it, so a malformed keyword fails only the bodies that do;
     * `gesso doctor` calls this to report it without one. Only subschemas
     * opis reads under the schema's draft are followed (see
     * {@see self::readSubschemas()}); `$defs` are not, since the loader
     * inlines every `$ref`.
     *
     * A subschema this runner already compiled is skipped, failed or not: the
     * loader copies a `$ref` target into every place that uses it, and one
     * error is reported once.
     *
     * @throws SchemaException the error validation throws for the same schema
     */
    public function compile(object $jsonSchema): void
    {
        $loader = $this->newValidator()->loader();
        $draft = $this->draftOf($loader, $jsonSchema, $loader->parser()->defaultDraftVersion());
        if ($this->firstCompile($jsonSchema, $draft)) {
            $this->compileOne($loader, $jsonSchema, $draft);
            foreach (self::referredDefinitions($jsonSchema) as $definition) {
                $definitionDraft = $this->draftOf($loader, $definition, $draft);
                if ($this->firstCompile($definition, $definitionDraft)) {
                    $this->compileOne($loader, $definition, $definitionDraft);
                }
            }
        }
    }

    /**
     * Validate `$data` against `$jsonSchema` (typically both converted via
     * {@see ObjectConverter::convert()}; opis also accepts `true` / `false`
     * top-level schemas and raw scalars). Returns one {@see SchemaViolation}
     * per reported error; `[]` means valid. Pointers are RFC 6901 (`''` root), while
     * {@see SchemaViolation::displayPath()} keeps the legacy `'/'` rendering
     * used in flat error prose.
     *
     * @return list<SchemaViolation>
     */
    public function validateStructured(mixed $jsonSchema, mixed $data): array
    {
        return $this->validateAt(null, static fn(): mixed => $jsonSchema, $data);
    }

    /**
     * {@see self::validateStructured()} for a schema that sits at a known
     * place in a spec {@see OpenApiSpecLoader} has cached. `$schema` builds
     * the converted schema object and only runs when `$location` is not
     * remembered, so a repeat validation neither converts nor fingerprints.
     *
     * `$location` must determine the result of `$schema`: the spec name, the
     * place in it, and every argument the conversion takes. `null` keeps the
     * fingerprint path.
     *
     * @param Closure(): mixed $schema
     *
     * @return list<SchemaViolation>
     */
    public function validateAt(?string $location, Closure $schema, mixed $data): array
    {
        $result = $this->run($location, $schema, $data);

        if ($result->isValid()) {
            return [];
        }

        return $this->violations($result);
    }

    /**
     * Whether {@see self::validateAt()} would report no violation, without
     * formatting any.
     *
     * @param Closure(): mixed $schema
     */
    public function acceptsAt(?string $location, Closure $schema, mixed $data): bool
    {
        return $this->run($location, $schema, $data)->isValid();
    }

    /**
     * Convert an OpenAPI Schema Object, validate `$value` against it, and
     * render every violation as a {@see NamedError} for the named spec object
     * (`$prefix` is the bracket label, e.g. `query.limit`; the violation's
     * display path is appended to it unless the violation sits at the root).
     *
     * `$scope` names the spec object that owns `$prefix` (an operation, or one
     * of its responses) in a spec {@see OpenApiSpecLoader} has cached, and
     * lets the schema be remembered by location ({@see self::validateAt()}).
     * Pass it only when `$schema` was read from that cached spec.
     *
     * @param array<string, mixed> $schema
     *
     * @return list<NamedError>
     */
    public function validateNamed(
        string $name,
        string $prefix,
        array $schema,
        mixed $value,
        OpenApiVersion $version,
        SchemaContext $context,
        ?string $jsonSchemaDialect = null,
        ?string $scope = null,
    ): array {
        $violations = $this->validateAt(...self::named($prefix, $schema, $value, $version, $context, $jsonSchemaDialect, $scope));

        $errors = [];
        foreach ($violations as $violation) {
            $suffix = $violation->displayPath() === '/' ? '' : $violation->displayPath();
            // The value of a credential-like parameter or header is never echoed.
            if (($violation->actual !== null || $violation->properties !== null) && CurlCommandFormatter::isSensitiveName($name)) {
                $violation = $violation->redacted();
            }
            $errors[] = new NamedError($name, "[{$prefix}{$suffix}] {$violation->message}", $violation->instancePath, $violation->keyword, $violation);
        }

        return $errors;
    }

    /**
     * The keyword and RFC 6901 instance pointer of each violation
     * {@see self::validateNamed()} reports, without rendering messages.
     *
     * @internal for the fuzz wire check, which only matches them
     *
     * @param array<string, mixed> $schema
     *
     * @return list<array{string, string}>
     */
    public function violatedNamed(
        string $prefix,
        array $schema,
        mixed $value,
        OpenApiVersion $version,
        SchemaContext $context,
        ?string $jsonSchemaDialect = null,
        ?string $scope = null,
    ): array {
        $error = $this->run(...self::named($prefix, $schema, $value, $version, $context, $jsonSchemaDialect, $scope))->error();
        if ($error === null) {
            return [];
        }

        $violated = [];
        foreach ($this->errorFormatter->format(
            $error,
            true,
            static fn(ValidationError $entryError): string => $entryError->keyword(),
            static fn(ValidationError $entryError): string => self::instancePointer($entryError->data()->fullPath()),
        ) as $path => $keywords) {
            foreach ($keywords as $keyword) {
                $violated[] = [$keyword, (string) $path];
            }
        }

        return $violated;
    }

    /**
     * The `$defs` the converter added for recursive schemas. Told from the
     * author's, which nothing refers to once the resolver is done, by the origin.
     *
     * @return list<object>
     */
    private static function referredDefinitions(object $jsonSchema): array
    {
        $definitions = $jsonSchema->{'$defs'} ?? null;

        return is_object($definitions)
            ? array_values(array_filter((array) $definitions, static fn(mixed $definition): bool => is_object($definition) && isset($definition->{OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION})))
            : [];
    }

    /**
     * {@see self::validateNamed()}'s location, converted schema, and value.
     *
     * @param array<string, mixed> $schema
     *
     * @return array{?string, Closure(): mixed, mixed}
     */
    private static function named(
        string $prefix,
        array $schema,
        mixed $value,
        OpenApiVersion $version,
        SchemaContext $context,
        ?string $jsonSchemaDialect,
        ?string $scope,
    ): array {
        return [
            $scope === null ? null : serialize([$scope, $prefix, $version, $context, $jsonSchemaDialect]),
            static fn(): mixed => ObjectConverter::convertSchema(OpenApiSchemaConverter::convert($schema, $version, $context, null, $jsonSchemaDialect)),
            ObjectConverter::convert($value),
        ];
    }

    /**
     * Whether `max_errors` may have kept opis from collecting violations
     * (issue #693). Opis records nothing about what it skips, but it applies
     * the cap to each `properties` / `items` / ... keyword and each
     * `required` list on its own, so one that holds the cap may have had
     * more. At `max_errors` 1 opis also stops at the first failing keyword,
     * so every failure may hide more. A keyword that failed exactly
     * `max_errors` times reads as cut too: telling the two apart takes a
     * second validation.
     */
    private static function reachedCap(ValidationError $error, int $cap): bool
    {
        $subErrors = $error->subErrors();
        $held = $error->keyword() === 'required' ? count((array) ($error->args()['missing'] ?? [])) : count($subErrors);
        // The unnamed node only groups the keywords that failed at one place; opis does not cap it.
        if ($error->keyword() !== '' && $held >= $cap) {
            return true;
        }

        foreach ($subErrors as $subError) {
            if (self::reachedCap($subError, $cap)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where in the validated schema the error was raised, and the failing and
     * expected values as short JSON excerpts (v3 vision item A3).
     *
     * `schema_pointer` is an RFC 6901 pointer into the schema the validator
     * ran (built from the operation's schema by `$ref` inlining and OpenAPI
     * 3.0 conversion), ending at the failing keyword when that keyword is
     * present there. It may run through `/$defs/<name>`, whose names are not
     * part of the contract; `origin` is the stable location. `actual` is the
     * JSON encoding of a scalar failing value; objects and arrays are left out
     * (`null`), and a value under a credential-like property name or a
     * `format: password` schema is replaced by `<redacted>`. `expected` is the JSON encoding of the
     * keyword's value when that value is a scalar or a list of scalars; a
     * subschema (`oneOf`, `items`, ...) is left out. `origin` is
     * {@see self::origin()} from `$root`, the validated schema, and
     * `properties` is {@see self::properties()}.
     *
     * @return array{schema_pointer: ?string, actual: ?string, expected: ?string, origin: ?SchemaOrigin, properties: ?IssueProperties}
     */
    private static function context(ValidationError $error, ?object $root, int $maxErrors): array
    {
        $keyword = $error->keyword();
        $schema = $error->schema()->info()->data();
        $declared = $schema instanceof stdClass && property_exists($schema, $keyword);
        $segments = $error->schema()->info()->path();
        if ($declared) {
            $segments[] = $keyword;
        }

        $sensitive = $schema instanceof stdClass && ($schema->format ?? null) === 'password';
        foreach ($error->data()->fullPath() as $segment) {
            $sensitive = $sensitive || (is_string($segment) && CurlCommandFormatter::isSensitiveName($segment));
        }

        $value = $error->data()->value();
        $actual = null;
        if ($value === null || is_scalar($value)) {
            $actual = $sensitive ? CurlCommandFormatter::REDACTED_PLACEHOLDER : self::excerpt($value);
        }

        $expected = null;
        if ($declared) {
            $constraint = $schema->{$keyword};
            $scalarList = is_array($constraint) && array_filter($constraint, static fn(mixed $item): bool => $item !== null && !is_scalar($item)) === [];
            if ($constraint === null || is_scalar($constraint) || $scalarList) {
                $expected = self::excerpt($constraint);
            }
        }

        return [
            'schema_pointer' => self::instancePointer($segments),
            'actual' => $actual,
            'expected' => $expected,
            'origin' => $root === null ? null : self::origin($root, $error->schema()->info()->path(), $schema),
            'properties' => self::properties($error, $sensitive, $maxErrors),
        ];
    }

    /**
     * The members a `required`, `additionalProperties: false` or
     * `unevaluatedProperties: false` error is about, null for any other. Opis
     * stops a `required` list at `max_errors`. Names the instance brought
     * are withheld under a credential-like name; `required` ones are the spec's.
     */
    private static function properties(ValidationError $error, bool $sensitive, int $maxErrors): ?IssueProperties
    {
        [$kind, $argument] = match ($error->keyword()) {
            'required' => [IssueProperties::MISSING, 'missing'],
            'additionalProperties', 'unevaluatedProperties' => [IssueProperties::UNEXPECTED, 'properties'],
            default => [null, ''],
        };
        if ($kind === null) {
            return null;
        }
        if ($sensitive && $kind === IssueProperties::UNEXPECTED) {
            return new IssueProperties($kind, [], true);
        }

        $found = (array) ($error->args()[$argument] ?? []);
        $names = [];
        $truncated = $kind === IssueProperties::MISSING && count($found) >= $maxErrors;
        foreach ($found as $name) {
            // PHP turns a numeric-looking member name into an int.
            $name = (string) $name;
            if (count($names) === self::MAX_PROPERTY_NAMES || preg_match('/^.{0,' . self::MAX_EXCERPT . '}$/suD', $name) !== 1) {
                $truncated = true;

                continue;
            }
            $names[] = $name;
        }

        return new IssueProperties($kind, $names, $truncated);
    }

    /**
     * Where the failing schema node was declared: the nearest
     * {@see OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION} on the way from the
     * root down `$path`. Null when the way does not end at `$node`, the node
     * is a boolean schema, or the nearest marker says the origin is mixed.
     *
     * @param array<int, int|string> $path
     */
    private static function origin(object $root, array $path, mixed $node): ?SchemaOrigin
    {
        $marker = OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION;
        $current = $root;
        $origin = $root->{$marker} ?? null;
        foreach ($path as $segment) {
            if (is_object($current)) {
                $current = $current->{$segment} ?? null;
            } elseif (is_array($current)) {
                $current = $current[$segment] ?? null;
            } else {
                return null;
            }
            if (is_object($current) && property_exists($current, $marker)) {
                $origin = $current->{$marker};
            }
        }

        if ($current !== $node || !$current instanceof stdClass || !is_array($origin) || !is_string($origin[1] ?? null)) {
            return null;
        }

        $file = $origin[0] ?? null;

        return new SchemaOrigin(is_string($file) ? $file : null, $origin[1]);
    }

    private static function excerpt(mixed $value): ?string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        if ($encoded === false) {
            return null;
        }

        return preg_replace('/^(.{' . self::MAX_EXCERPT . '}).+$/su', '$1…', $encoded) ?? $encoded;
    }

    /**
     * Render raw data-path segments as an RFC 6901 JSON Pointer. Not opis's
     * `JsonPointer::pathToString()`: it also percent-encodes names, which the
     * RFC does only in a URI fragment (#1120), and it returns `'/'` both for
     * the root and for the empty-string key.
     *
     * @param array<int, mixed> $segments
     */
    private static function instancePointer(array $segments): string
    {
        return implode('', array_map(static fn(mixed $segment): string => '/' . OpenApiRefResolver::escapePointerSegment((string) $segment), $segments));
    }

    /**
     * The subschemas of `$schema` opis' keyword parsers read under `$draft`
     * (opis 2.6, with {@see self::newParser()}'s options).
     *
     * @return list<mixed>
     */
    private static function readSubschemas(object $schema, string $draft): array
    {
        $legacy = $draft === '06' || $draft === '07';
        // Before 2019-09 a `$ref` hides its siblings.
        if ($legacy && property_exists($schema, '$ref')) {
            return [];
        }
        $children = [];
        foreach ((array) $schema as $keyword => $value) {
            $read = match ($keyword) {
                'additionalProperties', 'not', 'contains', 'propertyNames' => [$value],
                'properties', 'patternProperties', 'dependencies' => is_object($value) ? (array) $value : [],
                'allOf', 'anyOf', 'oneOf' => is_array($value) ? $value : [],
                'items' => is_array($value) && $draft !== '2020-12' ? $value : [$value],
                'prefixItems' => $draft === '2020-12' && is_array($value) ? $value : [],
                // Read beside an array `items` only, and not at all under 2020-12.
                'additionalItems' => $draft !== '2020-12' && is_array($schema->items ?? null) ? [$value] : [],
                // `then` and `else` are read with `if` only, from Draft 07.
                'if' => $draft !== '06' ? [$value, $schema->then ?? null, $schema->else ?? null] : [],
                'dependentSchemas' => !$legacy && is_object($value) ? (array) $value : [],
                'unevaluatedItems', 'unevaluatedProperties' => !$legacy ? [$value] : [],
                // `contentSchema` is never read: its parser exists from
                // 2019-09, content decoding only for Draft 06 and 07.
                default => [],
            };
            foreach ($read as $child) {
                $children[] = $child;
            }
        }

        return $children;
    }

    /** opis keeps a parse error in an {@see ExceptionSchema}, thrown when validated. */
    private function compileOne(SchemaLoader $loader, object $schema, string $draft): void
    {
        $parsed = $loader->loadObjectSchema($schema);
        if ($parsed instanceof ExceptionSchema) {
            $parsed->validate(new ValidationContext(null, $loader));
        }
        foreach (self::readSubschemas($schema, $draft) as $child) {
            if (!is_object($child)) {
                continue;
            }
            $childDraft = $this->draftOf($loader, $child, $draft);
            if ($this->firstCompile($child, $childDraft)) {
                $this->compileOne($loader, $child, $childDraft);
            }
        }
    }

    /** The draft opis parses `$schema` under: its own `$schema`, else `$inherited`. */
    private function draftOf(SchemaLoader $loader, object $schema, string $inherited): string
    {
        $declared = $schema->{'$schema'} ?? null;

        return (is_string($declared) ? $loader->parser()->parseDraftVersion($declared) : null) ?? $inherited;
    }

    /** serialize() tells `INF`, `NAN` and `-0.0` apart, where json_encode() fails. */
    private function firstCompile(object $schema, string $draft): bool
    {
        $key = hash('xxh128', $draft . serialize($schema));
        if (isset($this->compiled[$key])) {
            return false;
        }
        $this->compiled[$key] = true;

        return true;
    }

    /**
     * @param Closure(): mixed $schema
     */
    private function run(?string $location, Closure $schema, mixed $data): ValidationResult
    {
        // Hashed only to keep the map small: a location runs to a few hundred bytes.
        $location = $location === null ? null : $this->maxErrors . ':' . hash('xxh128', $location);
        $key = $location === null ? null : self::$locations[$location] ?? null;
        $entry = $key === null ? null : self::$shared[$key] ?? null;
        $jsonSchema = null;
        $serialized = '';
        if ($entry === null) {
            // Callers convert the schema to a fresh object graph on every
            // call, and opis caches a parsed schema by object identity. The
            // content fingerprint maps equivalent graphs back to the one
            // already parsed. Boolean schemas are not objects and are never
            // kept.
            $jsonSchema = $schema();
            $key = null;
            if (is_object($jsonSchema)) {
                $serialized = serialize($jsonSchema);
                $key = $this->maxErrors . ':' . hash('sha256', $serialized);
                $entry = self::$shared[$key] ?? null;
            }
        }
        [$validator, $jsonSchema] = $entry ?? [$this->newValidator(), $jsonSchema];
        $result = $validator->validate($data, $jsonSchema);

        if ($key !== null) {
            // Only after opis accepted the schema, so one it refuses to load
            // is refused again on the next call. Re-appending keeps the map
            // ordered least recently used first.
            unset(self::$shared[$key]);
            self::$shared[$key] = $entry ?? [$validator, $jsonSchema, strlen($serialized) + self::SHARED_ENTRY_BYTES];
            if ($entry === null) {
                self::$sharedBytes += self::$shared[$key][2];
                while (self::$sharedBytes > self::$maxSharedBytes && count(self::$shared) > 1) {
                    $oldest = array_key_first(self::$shared);
                    self::$sharedBytes -= self::$shared[$oldest][2];
                    unset(self::$shared[$oldest]);
                }
            }
            if ($location !== null && !isset(self::$locations[$location])) {
                if (count(self::$locations) >= self::MAX_LOCATIONS) {
                    unset(self::$locations[array_key_first(self::$locations)]);
                }
                self::$locations[$location] = $key;
            }
        }

        return $result;
    }

    /**
     * @return list<SchemaViolation>
     */
    private function violations(ValidationResult $result): array
    {
        $error = $result->error();
        if ($error === null) {
            // Defensive: ValidationResult::isValid() is defined as
            // `$this->error === null`, so this branch is unreachable today.
            // Return a synthetic entry rather than letting a null slip to
            // ErrorFormatter::format() and producing a TypeError, so the
            // validator still surfaces *something* if the opis invariant
            // ever changes.
            return [new SchemaViolation('', null, 'Schema validation failed but opis reported no error detail.')];
        }

        // Every error's schema path starts at the schema the validator ran.
        $rootInfo = $error->schema()->info();
        $root = $rootInfo->path() === [] && is_object($rootInfo->data()) ? $rootInfo->data() : null;

        // Custom formatter callable so each entry keeps its keyword next to
        // the interpolated message; the custom key formatter produces RFC
        // 6901 pointers (root = '') instead of opis's default, which renders
        // the root and the empty-string key identically as '/'. Grouping and
        // order are otherwise exactly what `validate()` has always produced.
        /** @var array<string, list<FormattedEntry>> $formatted */
        $formatted = $this->errorFormatter->format(
            $error,
            true,
            fn(ValidationError $entryError, ?string $message = null): array => [
                'message' => $this->errorFormatter->formatErrorMessage($entryError, $message),
                'keyword' => $entryError->keyword(),
                ...self::context($entryError, $root, $this->maxErrors),
            ],
            static fn(ValidationError $entryError): string => self::instancePointer($entryError->data()->fullPath()),
        );

        $violations = [];
        foreach ($formatted as $path => $entries) {
            foreach ($entries as $entry) {
                $violations[] = new SchemaViolation(
                    $path,
                    $entry['keyword'],
                    $entry['message'],
                    $entry['schema_pointer'],
                    $entry['actual'],
                    $entry['expected'],
                    origin: $entry['origin'],
                    properties: $entry['properties'],
                );
            }
        }

        if ($violations !== [] && $this->maxErrors !== PHP_INT_MAX && ($this->maxErrors === 1 || self::reachedCap($error, $this->maxErrors))) {
            $violations[] = array_pop($violations)->asTruncated();
        }

        return $violations;
    }

    private function newValidator(): Validator
    {
        if (self::$parser === null) {
            self::$parser = self::newParser();
            // Converted schemas always carry an explicit `$schema`: Draft 07
            // for OAS 3.0 and the selected native dialect for OAS 3.1/3.2.
            // Keep the internal runner's bare-schema fallback at Draft 07 for
            // compatibility with callers and tests that exercise it directly.
            self::$parser->setDefaultDraftVersion('07');
        }

        return new Validator(
            new SchemaLoader(self::$parser, new SchemaResolver(), true),
            $this->maxErrors,
            $this->maxErrors === 1,
        );
    }
}
