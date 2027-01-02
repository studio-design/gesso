<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use Opis\JsonSchema\Resolvers\ContentEncodingResolver;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Exception\MalformedDiscriminatorException;
use Studio\Gesso\Internal\AdvisoryWarning;
use Studio\Gesso\Internal\SchemaCount;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\MalformedSpecNode;
use Studio\Gesso\Validation\Support\ObjectConverter;

use function array_diff_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function rtrim;
use function sort;
use function sprintf;
use function str_starts_with;
use function strtolower;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class OpenApiSchemaConverter
{
    /** Draft 2020-12 keys that don't exist in Draft 07 */
    private const DRAFT_2020_12_KEYS = [
        '$dynamicRef',
        '$dynamicAnchor',
        'contentSchema',
    ];

    /**
     * 2019-09 / 2020-12 keywords opis Draft 07 truly does not implement.
     * Pre-fix, this set wrongly included `patternProperties`,
     * `contentMediaType`, and `contentEncoding` — opis Draft 06+ DOES
     * implement those (see vendor/opis/json-schema/src/Parsers/Drafts/Draft06.php),
     * so warning that "the contract is NOT being enforced" was misinformation.
     * Only `unevaluatedProperties` and `unevaluatedItems` are genuinely
     * dropped silently by Draft 07 — those keep the warning so users notice.
     */
    private const DRAFT_2020_12_UNSUPPORTED_KEYS = [
        'unevaluatedProperties',
        'unevaluatedItems',
    ];

    /**
     * `format` keywords opis (Draft 06+) actually validates. Values outside
     * this set are silently accepted by opis regardless of the data, so
     * `format: emial` (typo for `email`) would pass any string. Mirrors
     * `vendor/opis/json-schema/src/Resolvers/FormatResolver.php` registrations.
     *
     * Re-check this list whenever `opis/json-schema` is upgraded — a new
     * format registered upstream that is not added here will warn as
     * "unknown" and spam users for spec-correct usage. The
     * `known_opis_formats_do_not_warn` regression test pins the current
     * set, so a stale list will surface as a test failure when a newly
     * supported format is asserted there.
     */
    private const KNOWN_OPIS_FORMATS = [
        'date',
        'time',
        'date-time',
        'duration',
        'uri',
        'uri-reference',
        'uri-template',
        'iri',
        'iri-reference',
        'regex',
        'ipv4',
        'ipv6',
        'hostname',
        'idn-hostname',
        'uuid',
        'email',
        'idn-email',
        'json-pointer',
        'relative-json-pointer',
    ];

    /**
     * The other names of the OpenAPI Format Registry
     * (https://spec.openapis.org/registry/format/). opis does not check them,
     * and supporting a registered format is optional, so they are accepted
     * without the unknown-format warning.
     */
    private const ADVISORY_FORMATS = [
        'base64url',
        'binary',
        'byte',
        'char',
        'commonmark',
        'date-time-local',
        'decimal',
        'decimal128',
        'double',
        'double-int',
        'float',
        'html',
        'http-date',
        'int8',
        'int16',
        'int32',
        'int64',
        'ipv4-cidr',
        'ipv6-cidr',
        'language',
        'media-range',
        'password',
        'sf-binary',
        'sf-boolean',
        'sf-decimal',
        'sf-integer',
        'sf-string',
        'sf-token',
        'time-local',
        'uint8',
        'uint16',
        'uint32',
        'uint64',
        'unixtime',
    ];

    /** What a reference to a recursive schema holds without keywords beside it. */
    private const REFERENCE = [
        '$ref' => true,
        OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION => true,
        OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION => true,
        OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION => true,
    ];

    /** `$id` of a converted schema with recursive definitions, when it declares none. */
    private const DEFINITION_ROOT = 'gesso:///schema';

    /** @var array<string, true> */
    private static array $warnedKeywords = [];

    /**
     * Definitions the schema being converted refers to, by their `$defs` name;
     * empty unless it reaches a {@see RecursiveSchema}. Reset by {@see self::convert()}.
     *
     * @var array<string, mixed>
     */
    private static array $definitions = [];

    /** @var array<string, array<string, array<array-key, mixed>>> `$defs` name => source schema, by the way it is read */
    private static array $definitionNames = [];

    /** Above 0 while converting a schema that refers to a recursive one. */
    private static int $definitionDepth = 0;

    /** What a `$ref` to a definition starts with: absolute, or an `$id` in between would capture it. */
    private static string $definitionBase = '';

    /** The dialect a definition without a `$schema` of its own is read under. */
    private static string $rootDialect = '';

    /** opis' own list of the encodings its Draft 06/07 `contentEncoding` decodes. */
    private static ?ContentEncodingResolver $contentEncodings = null;

    /**
     * Convert an OpenAPI Schema Object into the dialect used for validation.
     * OAS 3.0 is lowered to Draft 07; OAS 3.1/3.2 retain native JSON Schema
     * keywords and are evaluated using their declared dialect (2020-12 by
     * default).
     *
     * `$context` drives asymmetric handling of `readOnly` / `writeOnly`:
     * in `Request` context, `readOnly` properties are turned into forbidden
     * subschemas (boolean `false`) and stripped from `required`; in `Response`
     * context the same happens for `writeOnly`. `null` (a Schema-level example,
     * which describes both directions) forbids neither. See `SchemaContext`
     * for the motivating OpenAPI semantics.
     *
     * A recursive schema is returned with `$defs`.
     *
     * `$discriminator` carries the resolved root + enforce gate for
     * `discriminator.mapping` / 3.2 `defaultMapping` lowering (Issues #262
     * and #273). `null` (the default for
     * callers that cannot enforce — parameter / header validators) is
     * normalised to {@see DiscriminatorContext::disabled()}, under
     * which `discriminator` is stripped rather than enforced.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function convert(
        array $schema,
        OpenApiVersion $version = OpenApiVersion::V3_0,
        ?SchemaContext $context = SchemaContext::Response,
        ?DiscriminatorContext $discriminator = null,
        ?string $jsonSchemaDialect = null,
    ): array {
        $hasDeclaredDialect = array_key_exists('$schema', $schema);
        $declaredDialect = $hasDeclaredDialect ? $schema['$schema'] : null;
        if ($hasDeclaredDialect && !is_string($declaredDialect)) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::UnsupportedJsonSchemaDialect,
                sprintf('Unsupported `$schema`: expected a URI string, got %s.', get_debug_type($declaredDialect)),
            );
        }

        $dialect = $version === OpenApiVersion::V3_0
            ? OpenApiSchemaDialect::DRAFT_07
            : ($hasDeclaredDialect ? $declaredDialect : ($jsonSchemaDialect ?? OpenApiSchemaDialect::OAS_3_1));
        OpenApiSchemaDialect::assertSupported($dialect, $hasDeclaredDialect ? '$schema' : 'jsonSchemaDialect');

        $id = is_string($schema['$id'] ?? null) ? $schema['$id'] : self::DEFINITION_ROOT;
        self::$definitionBase = rtrim($id, '#') . '#/$defs/';
        self::$rootDialect = $dialect;
        self::$definitions = is_array($schema['$defs'] ?? null) ? $schema['$defs'] : [];
        self::$definitionNames = [];
        self::$definitionDepth = 0;
        $source = $schema;

        try {
            self::convertInPlace($schema, $version, $context, $discriminator ?? DiscriminatorContext::disabled(), $dialect);
        } catch (RecursiveSchemaReached) {
            // Start over with every referenced schema a shared definition.
            $schema = $source;
            unset($schema['$anchor']);
            self::$definitionDepth = 1;
            self::convertInPlace($schema, $version, $context, $discriminator ?? DiscriminatorContext::disabled(), $dialect);
            $schema['$defs'] = (is_array($schema['$defs'] ?? null) ? $schema['$defs'] : []) + self::$definitions;
            $schema['$id'] = $id;
        } finally {
            self::$definitions = self::$definitionNames = [];
            self::$definitionDepth = 0;
        }
        $schema['$schema'] = OpenApiSchemaDialect::validatorDialect($dialect);

        return $schema;
    }

    /**
     * Give array-only schema consumers the object equivalent of a boolean
     * schema. The caller checks that the document permits such a root.
     *
     * @see https://json-schema.org/draft/2020-12/json-schema-core#name-boolean-json-schemas
     *
     * @return array<string, mixed>
     */
    public static function booleanSchema(bool $accept): array
    {
        return $accept ? [] : ['not' => true];
    }

    /**
     * Reset the per-process "already-warned" set used by
     * {@see warnIfUsesUnsupportedKeywords()}. Test seam — production code
     * never needs this.
     *
     * @internal
     */
    public static function resetWarningStateForTesting(): void
    {
        self::$warnedKeywords = [];
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function convertInPlace(
        array &$schema,
        OpenApiVersion $version,
        ?SchemaContext $context,
        DiscriminatorContext $discriminator,
        string $dialect,
    ): void {
        if ($version !== OpenApiVersion::V3_0 && array_key_exists('$schema', $schema)) {
            if (!is_string($schema['$schema'])) {
                throw new InvalidOpenApiSpecException(
                    InvalidOpenApiSpecReason::UnsupportedJsonSchemaDialect,
                    sprintf('Unsupported `$schema`: expected a URI string, got %s.', get_debug_type($schema['$schema'])),
                );
            }
            $schema['$schema'] = OpenApiSchemaDialect::validatorDialect($schema['$schema']);
        }

        if (isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION]) && $schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION] instanceof RecursiveSchema) {
            if (self::$definitionDepth === 0) {
                throw new RecursiveSchemaReached();
            }
            $recursive = $schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION];
            $definitionDialect = is_string($schema['$schema'] ?? null) ? $schema['$schema'] : $dialect;
            unset($schema['$schema']);
            // Keywords beside the reference join the definition, as they join
            // any other target: `readOnly` there lifts a `required` here.
            $definition = array_diff_key($schema, self::REFERENCE) === []
                ? $recursive->schema()
                : [OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION => false] + RecursiveSchema::unfold($schema, $definitionDialect);
            $schema = ['$ref' => self::$definitionBase . self::definition($recursive->name, $definition, $version, $context, $discriminator, $definitionDialect)];
        }

        // Check the value first so integer-only schemas need no count
        // normalizer, even when they declare several size bounds.
        foreach ($schema as $keyword => $value) {
            if (is_float($value) && in_array($keyword, SchemaCount::KEYWORDS, true)) {
                $schema[$keyword] = SchemaCount::normalize($value);
            }
        }
        unset($value);

        $implicitDiscriminatorValues = isset($schema['discriminator']) ? self::implicitDiscriminatorValues($schema) : [];

        // Runs before the keyword warnings below so a no-op empty map is not
        // reported as an unenforced constraint.
        self::dropEmptySchemaMaps($schema);

        if ($version === OpenApiVersion::V3_0) {
            self::handleNullable($schema);
            self::normalizeOpenApi30ExclusiveBounds($schema);
            unset($schema['$schema']);
            self::removeKeys($schema, self::DRAFT_2020_12_KEYS);
            self::warnIfUsesUnsupportedKeywords($schema);
            self::warnIfDependentKeywordsPresent($schema);
        }

        // A nested resource can override its inherited dialect. OpenAPI
        // 3.0 discarded the declaration above and stays on Draft 07.
        $dialect = $schema['$schema'] ?? $dialect;

        self::warnIfUnknownFormat($schema);
        if (isset($schema['contentEncoding'])) {
            self::dropUndecodableContent($schema);
        }

        // `discriminator` is OAS-only (not a JSON Schema keyword) and is
        // therefore not among the annotations removed below — it is consumed by
        // lowerDiscriminator() at the end of this method, which either lowers
        // its `mapping` into enforceable `if`/`then` conditionals or strips it
        // (see Issue #262). Running the lowering last lets it convert the
        // resolved subtype it inlines into each `then` with the recursion guard
        // active, without the generic combiner recursion below re-visiting it.
        // OpenAPI annotations that do not affect validation.
        unset(
            $schema['xml'],
            $schema['externalDocs'],
            $schema['example'],
            $schema['examples'],
            $schema['deprecated'],
            $schema[OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION],
            $schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION],
        );
        // Enforce readOnly/writeOnly on this object's own `properties` before
        // recursing: the recursive call's 3.0 key scrub will strip the child's
        // top-level marker, so an enforcement pass that looks at child
        // subschemas only sees the keyword while we are still at the parent.
        // It also avoids needlessly descending into a subtree we're about to
        // replace with boolean `false`.
        if ($context !== null && isset($schema['properties']) && is_array($schema['properties'])) {
            self::enforceContextOnProperties($schema, $context);
        }

        if ($version === OpenApiVersion::V3_0) {
            unset($schema['nullable'], $schema['readOnly'], $schema['writeOnly']);
        }

        // A value below this one is routed by its own discriminator. Only
        // shared definitions end that; copies of one another would not.
        $below = self::$definitionDepth === 0 || $discriminator->activeSignatures === []
            ? $discriminator
            : new DiscriminatorContext($discriminator->root, $discriminator->enforce);
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as &$property) {
                self::convertSubschemaInPlace($property, $version, $context, $below, $dialect);
            }
            unset($property);
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            // A non-empty list is the Draft 07 / OAS 3.0 tuple form. An empty
            // array cannot be the tuple form — the Draft 07 metaschema requires
            // `minItems: 1` there — so it is the empty Schema Object `{}`, and
            // convertSubschemaInPlace() normalises it below.
            if ($schema['items'] !== [] && array_is_list($schema['items'])) {
                foreach ($schema['items'] as &$item) {
                    self::convertSubschemaInPlace($item, $version, $context, $below, $dialect);
                }
                unset($item);
            } else {
                self::convertSubschemaInPlace($schema['items'], $version, $context, $below, $dialect);
            }
        }

        // Exploration consumes this same tree. An ignored tuple keyword
        // must not constrain its samples under Draft 06, 07 or 2019-09.
        if (isset($schema['prefixItems']) && !OpenApiSchemaDialect::sameDialect($dialect, OpenApiSchemaDialect::DRAFT_2020_12)) {
            unset($schema['prefixItems']);
        }
        if (isset($schema['prefixItems']) && is_array($schema['prefixItems'])) {
            foreach ($schema['prefixItems'] as &$item) {
                self::convertSubschemaInPlace($item, $version, $context, $below, $dialect);
            }
            unset($item);
        }

        // OAS 3.0 inherits Draft 04's `additionalItems`; recurse into a
        // hand-authored schema so nullable and OpenAPI annotations are still
        // handled inside it.
        if (isset($schema['additionalItems'])) {
            self::convertSubschemaInPlace($schema['additionalItems'], $version, $context, $below, $dialect);
        }

        foreach (['allOf', 'oneOf', 'anyOf'] as $combiner) {
            if (isset($schema[$combiner]) && is_array($schema[$combiner])) {
                foreach ($schema[$combiner] as &$item) {
                    self::convertSubschemaInPlace($item, $version, $context, $discriminator, $dialect);
                }
                unset($item);
            }
        }

        if (isset($schema['additionalProperties'])) {
            self::convertSubschemaInPlace($schema['additionalProperties'], $version, $context, $below, $dialect);
        }

        if (isset($schema['not'])) {
            self::convertSubschemaInPlace($schema['not'], $version, $context, $discriminator, $dialect);
        }

        // Descend into the remaining subschema positions opis Draft 07
        // honours (#214). Without this, OAS-only and 2020-12-only keywords
        // nested inside them survive untouched into the validator and opis
        // silently ignores them — the same silent-bypass class fixed by
        // #213 for `prefixItems` siblings. `dependentSchemas` is a 2019-09
        // keyword whose outer form opis Draft 07 ignores entirely; we still
        // recurse into its values for hygiene and to stay symmetric with
        // the other map-of-schemas positions.
        foreach (['if', 'then', 'else', 'propertyNames', 'contains'] as $key) {
            if (isset($schema[$key])) {
                self::convertSubschemaInPlace($schema[$key], $version, $context, $key === 'propertyNames' || $key === 'contains' ? $below : $discriminator, $dialect);
            }
        }

        if (isset($schema['patternProperties']) && is_array($schema['patternProperties'])) {
            foreach ($schema['patternProperties'] as &$sub) {
                self::convertSubschemaInPlace($sub, $version, $context, $below, $dialect);
            }
            unset($sub);
        }

        // Draft 07's `dependencies` holds either a subschema or a list of
        // property names per key; only the subschema form is converted, and an
        // empty value is normalised as the empty Schema Object — which for this
        // keyword agrees with the empty-name-list reading anyway, since both
        // constrain nothing.
        if (isset($schema['dependencies']) && is_array($schema['dependencies'])) {
            foreach ($schema['dependencies'] as &$sub) {
                if ($sub === [] || $sub instanceof UnresolvedRef || (is_array($sub) && !array_is_list($sub))) {
                    self::convertSubschemaInPlace($sub, $version, $context, $discriminator, $dialect);
                }
            }
            unset($sub);
        }

        if (isset($schema['dependentSchemas']) && is_array($schema['dependentSchemas'])) {
            foreach ($schema['dependentSchemas'] as &$sub) {
                // A non-empty list-shaped value here belongs under
                // `dependentRequired` (an array of property names), not
                // `dependentSchemas` (a map of schemas). Skip descent so a
                // sibling-keyword misuse remains a no-op rather than being
                // silently routed through schema lowering — the same
                // silent-defect class the rest of this method exists to
                // surface. An *empty* array is the empty Schema Object.
                if ($sub === [] || $sub instanceof UnresolvedRef || (is_array($sub) && !array_is_list($sub))) {
                    self::convertSubschemaInPlace($sub, $version, $context, $discriminator, $dialect);
                }
            }
            unset($sub);
        }

        if ($version !== OpenApiVersion::V3_0) {
            foreach (['contentSchema', 'unevaluatedProperties', 'unevaluatedItems'] as $key) {
                if (isset($schema[$key])) {
                    self::convertSubschemaInPlace($schema[$key], $version, $context, $below, $dialect);
                }
            }

            if (isset($schema['$defs']) && is_array($schema['$defs'])) {
                foreach ($schema['$defs'] as &$sub) {
                    self::convertSubschemaInPlace($sub, $version, $context, $discriminator, $dialect);
                }
                unset($sub);
            }
        }

        // Consume `discriminator` last: when enforcing, lower its `mapping`
        // into `if`/`then` conditionals (resolving + converting each subtype
        // it references); otherwise strip it. Running after the combiner
        // recursion above means the lowered `allOf` entries we append are
        // already converted by lowerDiscriminator itself and are not
        // re-visited here. See Issue #262.
        if (array_key_exists('discriminator', $schema)) {
            self::lowerDiscriminator($schema, $version, $context, $discriminator, $implicitDiscriminatorValues, $dialect);
        }
    }

    /**
     * Convert a definition once per way it can be read here, and return its
     * `$defs` name. One that applies to the value a discriminator branch is
     * judging keeps the branch's guard.
     *
     * @param array<array-key, mixed> $schema
     */
    private static function definition(
        string $name,
        array $schema,
        OpenApiVersion $version,
        ?SchemaContext $context,
        DiscriminatorContext $discriminator,
        string $dialect,
    ): string {
        $signatures = array_keys($discriminator->activeSignatures);
        sort($signatures);
        $key = $name . "\0" . $dialect . "\0" . implode("\0", $signatures);
        foreach (self::$definitionNames[$key] ?? [] as $known => $source) {
            // The copies of one target share their storage, so this rarely compares content.
            if ($source === $schema) {
                return (string) $known;
            }
        }

        for ($unique = $name, $i = 2; array_key_exists($unique, self::$definitions); $i++) {
            $unique = $name . '_' . $i;
        }
        self::$definitionNames[$key][$unique] = $schema;
        self::$definitions[$unique] = true;
        self::$definitionDepth++;
        self::convertSubschemaInPlace($schema, $version, $context, $discriminator, $dialect, true);
        self::$definitionDepth--;
        if (is_array($schema) && $dialect !== self::$rootDialect) {
            $schema['$schema'] ??= OpenApiSchemaDialect::validatorDialect($dialect);
        }
        self::$definitions[$unique] = $schema;

        return $unique;
    }

    /**
     * Drop map-valued keywords whose value decoded as an empty PHP array.
     *
     * Sibling of the empty Schema Object problem in
     * {@see convertSubschemaInPlace()}: `properties: {}` and friends are legal,
     * common OpenAPI, but `json_decode(..., true)` hands them to us as `[]` and
     * opis rejects the list form outright (`properties must be an object`). An
     * empty map of schemas — or of required-property lists — constrains
     * nothing, so removing the keyword is exactly equivalent to keeping it and
     * needs no object/array distinction to survive downstream. `$defs` /
     * `definitions` are included for uniformity: they only ever hold `$ref`
     * targets, and an empty one holds none.
     *
     * @param array<string, mixed> $schema
     */
    private static function dropEmptySchemaMaps(array &$schema): void
    {
        foreach (
            [
                'properties',
                'patternProperties',
                'dependencies',
                'dependentSchemas',
                'dependentRequired',
                '$defs',
                'definitions',
            ] as $keyword
        ) {
            if (($schema[$keyword] ?? null) === []) {
                unset($schema[$keyword]);
            }
        }
    }

    /**
     * Convert one subschema slot in place, normalising the empty Schema Object.
     *
     * `OpenApiSpecLoader` decodes with `json_decode(..., true)`, which collapses
     * the empty JSON object `{}` and the empty array `[]` onto the same PHP
     * `[]`. In a *schema* position that ambiguity is fatal: an empty Schema
     * Object is legal, idiomatic OpenAPI meaning "any value"
     * (`additionalProperties: {}`, `properties: {x: {}}`, `items: {}`,
     * `not: {}`), but it reaches opis as a JSON array and is rejected with
     * `InvalidKeywordException: … must be a json schema` — or, for
     * `{items: {}, additionalItems: false}`, is silently read as the empty
     * tuple form and turns a compliant array into a contract violation
     * (Issue #478).
     *
     * Boolean `true` is the canonical equivalent of `{}` in every draft this
     * package targets, and unlike a `stdClass` it survives
     * {@see MalformedSpecNode} guards and
     * {@see ObjectConverter::convert()}
     * unchanged, so the normalisation happens once here rather than in a
     * post-hoc pass that cannot tell schema position from data.
     *
     * Only schema positions route through this method. Keyword-value positions
     * whose value genuinely is an array — `enum`, `required`, `allOf` / `anyOf`
     * / `oneOf`, `prefixItems`, `examples` — keep their empty arrays as arrays.
     */
    private static function convertSubschemaInPlace(
        mixed &$slot,
        OpenApiVersion $version,
        ?SchemaContext $context,
        DiscriminatorContext $discriminator,
        string $dialect,
        bool $isDefinition = false,
    ): void {
        if (!is_array($slot)) {
            // Only a schema that a discriminator names is read without the
            // `$ref` that would have confined it to its operations.
            if ($slot instanceof UnresolvedRef) {
                throw new MalformedDiscriminatorException($slot->message);
            }

            return;
        }

        // The resolver copied each target into every place that refers to it.
        // Schemas of a cycle refer to the same ones over and over: share them.
        if (self::$definitionDepth > 0 && !$isDefinition) {
            $pointer = $slot[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION][1] ?? null;
            if (is_string($pointer) && !isset($slot['$ref'])) {
                $slot = ['$ref' => self::$definitionBase . self::definition(RecursiveSchema::definitionName($pointer), $slot, $version, $context, $discriminator, is_string($slot['$schema'] ?? null) ? $slot['$schema'] : $dialect)];

                return;
            }
        }

        if (self::$definitionDepth > 0) {
            // Half the bytes of a large document, read by nothing past this point.
            unset($slot['description'], $slot['$anchor']);
            foreach ($slot as $keyword => $_) {
                if (is_string($keyword) && str_starts_with($keyword, 'x-') && $keyword !== OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION && $keyword !== OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION && $keyword !== OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION) {
                    unset($slot[$keyword]);
                }
            }
        }

        /** @var array<string, mixed> $slot */
        self::convertInPlace($slot, $version, $context, $discriminator, $dialect);

        // Checked after conversion, not before: an annotation-only subschema
        // (`{nullable: true}`, `{example: 1}`, `{deprecated: true}`) is empty
        // only once convertInPlace() strips its OpenAPI keywords.
        if ($slot === []) {
            $slot = true;
        }
    }

    /**
     * OAS 3.0 inherits the boolean Draft Wright-00 form while opis consumes
     * Draft 07's numeric form. Preserve the bound before attaching the
     * Draft-07 dialect marker, otherwise `true` is interpreted as the number
     * one and changes the contract.
     *
     * @param array<string, mixed> $schema
     */
    private static function normalizeOpenApi30ExclusiveBounds(array &$schema): void
    {
        foreach ([['minimum', 'exclusiveMinimum'], ['maximum', 'exclusiveMaximum']] as [$inclusive, $exclusive]) {
            if (!is_bool($schema[$exclusive] ?? null)) {
                continue;
            }
            if ($schema[$exclusive] === true && (is_int($schema[$inclusive] ?? null) || is_float($schema[$inclusive] ?? null))) {
                $schema[$exclusive] = $schema[$inclusive];
                unset($schema[$inclusive]);
            } else {
                unset($schema[$exclusive]);
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function implicitDiscriminatorValues(array $schema): array
    {
        $values = [];
        foreach (['oneOf', 'anyOf'] as $combiner) {
            if (!is_array($schema[$combiner] ?? null)) {
                continue;
            }

            foreach ($schema[$combiner] as $alternative) {
                if (!is_array($alternative)) {
                    continue;
                }

                $name = $alternative[OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION] ?? null;
                if (is_string($name) && $name !== '') {
                    $values[$name] = true;
                }
            }
        }

        return array_keys($values);
    }

    /**
     * Replace the subschema of every context-forbidden property with boolean
     * `false` (Draft-07 canonical "this property must not appear") and prune
     * forbidden names from the parent `required` array.
     *
     * @param array<string, mixed> $schema
     */
    private static function enforceContextOnProperties(array &$schema, SchemaContext $context): void
    {
        /** @var array<string, mixed> $properties */
        $properties = $schema['properties'];
        $forbiddenKeyword = $context->forbiddenKeyword();
        $forbiddenNames = [];

        foreach ($properties as $name => $property) {
            if (!is_array($property) || !self::carriesMarker($property, $forbiddenKeyword)) {
                continue;
            }

            $properties[$name] = false;
            $forbiddenNames[] = $name;
        }

        if ($forbiddenNames === []) {
            return;
        }

        $schema['properties'] = $properties;

        if (!isset($schema['required']) || !is_array($schema['required'])) {
            return;
        }

        /** @var array<int, mixed> $required */
        $required = $schema['required'];
        $filtered = [];
        foreach ($required as $entry) {
            if (is_string($entry) && in_array($entry, $forbiddenNames, true)) {
                continue;
            }
            $filtered[] = $entry;
        }

        if ($filtered === []) {
            unset($schema['required']);

            return;
        }

        $schema['required'] = $filtered;
    }

    /**
     * Whether `$keyword` (`readOnly` / `writeOnly`) is `true` on every value
     * the schema accepts. JSON Schema collects the annotation from each
     * subschema that applies, and treats the instance as marked when any
     * occurrence is `true`: every `allOf` branch applies, so one marked
     * branch is enough (`id: {allOf: [{$ref: Id}]}`, the OpenAPI 3.0 way to
     * describe a reference). Which `oneOf` / `anyOf` branch applies depends on
     * the value, so those mark the property only when every branch is marked.
     *
     * @param array<mixed> $schema
     */
    private static function carriesMarker(array $schema, string $keyword): bool
    {
        if (isset($schema[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            $schema = RecursiveSchema::unfold($schema);
        }
        if (($schema[$keyword] ?? null) === true) {
            return true;
        }

        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
            if (is_array($branch) && self::carriesMarker($branch, $keyword)) {
                return true;
            }
        }

        foreach (['oneOf', 'anyOf'] as $combiner) {
            $branches = $schema[$combiner] ?? null;
            if (!is_array($branches) || $branches === []) {
                continue;
            }
            foreach ($branches as $branch) {
                if (!is_array($branch) || !self::carriesMarker($branch, $keyword)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Convert OpenAPI 3.0 nullable to JSON Schema compatible type.
     *
     * When `enum` is present alongside `nullable: true`, append `null` to the
     * enum so opis accepts null values — this matches the OAS 3.0 convention
     * (most spec authors don't list null inside `enum` even when nullable is on).
     *
     * @param array<string, mixed> $schema
     */
    private static function handleNullable(array &$schema): void
    {
        if (!isset($schema['nullable']) || $schema['nullable'] !== true) {
            return;
        }

        unset($schema['nullable']);

        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        if (isset($schema['type']) && is_string($schema['type'])) {
            $schema['type'] = [$schema['type'], 'null'];

            return;
        }

        foreach (['oneOf', 'anyOf'] as $combiner) {
            if (isset($schema[$combiner]) && is_array($schema[$combiner])) {
                $schema[$combiner][] = ['type' => 'null'];

                return;
            }
        }

        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            $allOf = $schema['allOf'];
            unset($schema['allOf']);
            $schema['oneOf'] = [
                ['allOf' => $allOf],
                ['type' => 'null'],
            ];
        }
    }

    /**
     * Issue a one-shot E_USER_WARNING for each Draft 2019-09 / 2020-12 keyword
     * we cannot honour through opis Draft 07. Without this, specs relying on
     * `patternProperties` / `unevaluatedProperties` / `contentMediaType` would
     * silently pass — a contract test that does not actually enforce the
     * contract is the worst possible failure mode.
     *
     * Warns once per keyword per process to avoid log spam in long test runs.
     *
     * @param array<string, mixed> $schema
     */
    private static function warnIfUsesUnsupportedKeywords(array $schema): void
    {
        foreach (self::DRAFT_2020_12_UNSUPPORTED_KEYS as $keyword) {
            if (!array_key_exists($keyword, $schema) || isset(self::$warnedKeywords[$keyword])) {
                continue;
            }

            self::$warnedKeywords[$keyword] = true;
            AdvisoryWarning::raise(
                sprintf(
                    "[OpenAPI Schema] '%s' is not supported by the JSON Schema Draft 07 validator opis uses internally. The keyword will be ignored — your spec's constraint is NOT being enforced. Consider rewriting using Draft 07 equivalents (additionalProperties, required, etc.).",
                    $keyword,
                ),
            );
        }
    }

    /**
     * Lower a schema's `discriminator` into enforceable Draft-07 conditionals,
     * including OpenAPI 3.2 `defaultMapping`, or strip it when enforcement is
     * off (Issues #262 and #273).
     *
     * `discriminator` is OAS-only — opis (Draft 07) cannot interpret it, so
     * historically the converter stripped it and the underlying `oneOf` /
     * `anyOf` was validated as a plain union: a body that lied about its type
     * (e.g. `kty=RSA` carrying EC-only fields) passed as long as it matched any
     * branch. When `$discriminator->enforce` is on, this rewrites the block
     * into an `allOf` the union-agnostic validator DOES honour:
     *
     *  - an unknown-value guard requiring the discriminator property to be
     *    present and one of the mapping keys; and
     *  - one `if`/`then` per mapping value, where `then` is the resolved
     *    subtype schema — so the discriminator value steers validation toward a
     *    single branch.
     *
     * Each resolved subtype is itself run through {@see convertInPlace()} with
     * the discriminator's signature added to the recursion guard: `$ref` is
     * eagerly inlined at load time, so a subtype typically re-contains the
     * base's `discriminator` (`allOf:[{$ref base}, …]`) and an unguarded
     * lowering would recurse forever.
     *
     * Structural defects (missing / non-string `propertyName`, non-array
     * `mapping`, non-string mapping value, unresolvable pointer, non-object
     * target) throw {@see MalformedDiscriminatorException} — caught by the body
     * validators' boundary and surfaced as one loud failure, consistent with
     * the {@see MalformedSpecNode}
     * guards. A bare `propertyName`-only discriminator, an empty `mapping`, the
     * off gate, and the no-root sentinel all strip silently (the historical
     * behaviour, minus the removed warning).
     *
     * @param array<string, mixed> $schema
     * @param list<string> $implicitValues component names referenced directly by adjacent oneOf/anyOf entries
     */
    private static function lowerDiscriminator(
        array &$schema,
        OpenApiVersion $version,
        ?SchemaContext $context,
        DiscriminatorContext $discriminator,
        array $implicitValues,
        string $dialect,
    ): void {
        // Off, or no root to resolve mapping pointers against → strip, matching
        // the pre-#262 behaviour (now without the E_USER_WARNING).
        if (!$discriminator->enforce || $discriminator->root === []) {
            unset($schema['discriminator']);

            return;
        }

        $block = $schema['discriminator'];
        if (!is_array($block)) {
            throw new MalformedDiscriminatorException(sprintf(
                "Malformed 'discriminator': expected object, got %s.",
                get_debug_type($block),
            ));
        }

        $propertyName = $block['propertyName'] ?? null;
        if (!is_string($propertyName) || $propertyName === '') {
            throw new MalformedDiscriminatorException(sprintf(
                "Malformed 'discriminator.propertyName': expected a non-empty string, got %s.",
                get_debug_type($block['propertyName'] ?? null),
            ));
        }

        $hasDefaultMapping = $version === OpenApiVersion::V3_2 && array_key_exists('defaultMapping', $block);
        $defaultMapping = $hasDefaultMapping ? $block['defaultMapping'] : null;
        if ($hasDefaultMapping && (!is_string($defaultMapping) || $defaultMapping === '')) {
            throw new MalformedDiscriminatorException(sprintf(
                "Malformed 'discriminator.defaultMapping': expected a non-empty string reference, got %s.",
                get_debug_type($defaultMapping),
            ));
        }

        // A bare discriminator (no mapping or 3.2 defaultMapping) is
        // documentation-only — strip it.
        if (!array_key_exists('mapping', $block) && !$hasDefaultMapping) {
            unset($schema['discriminator']);

            return;
        }

        $mapping = $block['mapping'] ?? [];
        if (!is_array($mapping)) {
            throw new MalformedDiscriminatorException(sprintf(
                "Malformed 'discriminator.mapping': expected object, got %s.",
                get_debug_type($mapping),
            ));
        }
        if ($mapping === [] && !$hasDefaultMapping) {
            unset($schema['discriminator']);

            return;
        }

        // Self-referential re-appearance via eager $ref inlining: the outer
        // lowering already enforces this exact discriminator on the matched
        // branch, so strip without re-lowering. This both terminates the
        // recursion and avoids combinatorial blow-up for large mappings.
        $signature = self::discriminatorSignature($propertyName, $mapping, $defaultMapping);
        if ($discriminator->hasSignature($signature)) {
            unset($schema['discriminator']);

            return;
        }

        $childContext = $discriminator->withSignature($signature);
        $knownValues = [];
        $explicitValues = [];
        /** @var list<array{value: string, pointer: string}> $routes */
        $routes = [];
        foreach ($mapping as $value => $pointer) {
            $value = (string) $value;
            $knownValues[] = $value;
            $explicitValues[$value] = true;

            if (!is_string($pointer)) {
                throw new MalformedDiscriminatorException(sprintf(
                    "Malformed 'discriminator.mapping[%s]': expected a string reference, got %s.",
                    $value,
                    get_debug_type($pointer),
                ));
            }

            $routes[] = ['value' => $value, 'pointer' => $pointer];
        }

        foreach ($implicitValues as $value) {
            if (isset($explicitValues[$value])) {
                continue;
            }

            $knownValues[] = $value;
            $routes[] = ['value' => $value, 'pointer' => $value];
        }

        $branches = [];
        foreach ($routes as $route) {
            $value = $route['value'];
            $pointer = $route['pointer'];

            $branches[] = [
                'if' => [
                    'properties' => [$propertyName => ['enum' => [$value]]],
                    'required' => [$propertyName],
                ],
                'then' => self::convertMappingTarget($value, $pointer, $version, $context, $childContext, $dialect),
            ];
        }

        $defaultSubschema = null;
        if (is_string($defaultMapping)) {
            $defaultSubschema = self::convertMappingTarget('default', $defaultMapping, $version, $context, $childContext, $dialect, 'defaultMapping');
        }

        $allOf = (isset($schema['allOf']) && is_array($schema['allOf'])) ? $schema['allOf'] : [];
        $knownValueCondition = [
            'properties' => [$propertyName => ['enum' => $knownValues]],
            'required' => [$propertyName],
        ];

        if ($defaultSubschema === null) {
            // OpenAPI 3.0/3.1 behavior: unknown or missing discriminator
            // values fail loudly when explicit mappings are enforced.
            $allOf[] = $knownValueCondition;
        } elseif ($knownValues !== []) {
            // OpenAPI 3.2: missing and unknown values route to
            // defaultMapping, while explicit values keep their mapped branch.
            $allOf[] = [
                'if' => ['not' => $knownValueCondition],
                'then' => $defaultSubschema,
            ];
        } else {
            // Without explicit or recoverable implicit mapping entries we can
            // still enforce the missing-value fallback and make the residual
            // unknown-value gap observable.
            $allOf[] = [
                'if' => ['not' => ['required' => [$propertyName]]],
                'then' => $defaultSubschema,
            ];
            $warningKey = 'discriminator.defaultMapping-without-explicit-mapping';
            if (!isset(self::$warnedKeywords[$warningKey])) {
                self::$warnedKeywords[$warningKey] = true;
                AdvisoryWarning::raise(
                    '[OpenAPI 3.2 discriminator] defaultMapping without an explicit or recoverable implicit mapping '
                    . 'can be enforced for a missing discriminator value, but unknown present values rely on the '
                    . 'underlying oneOf/anyOf.',
                );
            }
        }
        foreach ($branches as $branch) {
            $allOf[] = $branch;
        }
        $schema['allOf'] = $allOf;

        unset($schema['discriminator']);
    }

    /**
     * The subtype a mapping names. Through convertSubschemaInPlace(), not
     * convertInPlace(): a mapping may point at an empty Schema Object, and
     * `then: []` is not a schema opis accepts (#478).
     */
    private static function convertMappingTarget(
        string $value,
        string $pointer,
        OpenApiVersion $version,
        ?SchemaContext $context,
        DiscriminatorContext $discriminator,
        string $dialect,
        string $field = 'mapping',
    ): mixed {
        $subschema = self::resolveMappingTarget($value, $pointer, $discriminator->root, $field);
        if (self::$definitionDepth > 0 && $subschema !== [] && !isset($subschema[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION])) {
            // No `$ref` target and no component, so not shared yet: it may lead back here.
            self::detachOrigin($subschema);
            $subschema = ['$ref' => self::$definitionBase . self::definition(RecursiveSchema::definitionName($pointer), $subschema, $version, $context, $discriminator, $dialect)];
        } else {
            self::convertSubschemaInPlace($subschema, $version, $context, $discriminator, $dialect);
        }
        self::detachOrigin($subschema);

        return $subschema;
    }

    /**
     * A mapped subtype is copied in from elsewhere in the document, so the
     * origin of the schema it now sits under does not describe it. One without
     * its own origin (a `#/$defs/...` target) is marked unknown. A malformed
     * list is left a list, so the validator still rejects it.
     */
    private static function detachOrigin(mixed &$subschema): void
    {
        if (is_array($subschema) && !array_is_list($subschema)) {
            $subschema[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION] ??= false;
        }
    }

    /**
     * Resolve a single `discriminator.mapping` value to its subtype schema in
     * the root document. The value is either a JSON Pointer (`#/...`) or the
     * OAS bare-name shorthand, which resolves to `#/components/schemas/{name}`.
     * Reuses {@see OpenApiRefResolver}'s pointer logic so escape handling stays
     * in one place.
     *
     * @param array<string, mixed> $root
     *
     * @return array<string, mixed>
     */
    private static function resolveMappingTarget(
        string $value,
        string $pointer,
        array $root,
        string $field = 'mapping',
    ): array {
        $jsonPointer = str_starts_with($pointer, '#/')
            ? $pointer
            : '#/components/schemas/' . OpenApiRefResolver::escapePointerSegment($pointer);

        [$found, $target] = OpenApiRefResolver::resolvePointer($jsonPointer, $root);
        if (!$found) {
            throw new MalformedDiscriminatorException(sprintf(
                "Malformed 'discriminator.%s[%s]': '%s' does not resolve to a schema in the spec.",
                $field,
                $value,
                $pointer,
            ));
        }
        if (!is_array($target)) {
            throw new MalformedDiscriminatorException(sprintf(
                "Malformed 'discriminator.%s[%s]': '%s' must reference a schema object, got %s.",
                $field,
                $value,
                $pointer,
                MalformedSpecNode::describe($target),
            ));
        }

        /** @var array<string, mixed> $target */
        return $target;
    }

    /**
     * Stable identity for a discriminator: its property name plus the sorted
     * set of `key => target` mapping pairs. The recursion guard uses it to
     * detect the SAME discriminator re-appearing through eager `$ref` inlining
     * (the base↔subtype cycle), independent of declaration order. Folding the
     * resolved target into each pair means two genuinely distinct
     * discriminators that merely share a property name and key set do NOT
     * collide — only an identical mapping (the self-reference case) matches, so
     * a nested *distinct* discriminator is still lowered rather than silently
     * stripped (which would be a silent under-enforcement).
     *
     * A non-string mapping value is folded in by its type token; such a value
     * is rejected with a loud throw later in the lowering, so the rendering
     * here only needs to be stable, not meaningful.
     *
     * @param array<array-key, mixed> $mapping
     */
    private static function discriminatorSignature(string $propertyName, array $mapping, mixed $defaultMapping = null): string
    {
        $pairs = [];
        foreach ($mapping as $key => $value) {
            $pairs[] = (string) $key . "\0" . (is_string($value) ? $value : get_debug_type($value));
        }
        sort($pairs);

        return $propertyName . "\0" . implode("\0", $pairs) . "\0default\0"
            . (is_string($defaultMapping) ? $defaultMapping : get_debug_type($defaultMapping));
    }

    /**
     * Issue a one-shot E_USER_WARNING when a schema declares the 2019-09
     * keywords `dependentSchemas` or `dependentRequired`. opis Draft 07 does
     * not register either keyword (they are introduced in Draft 2019-09 —
     * see vendor/opis/json-schema/src/Parsers/Drafts/Draft201909.php), so
     * the property-dependency constraint is dropped wholesale: a payload
     * carrying the trigger property without its dependents passes silently.
     *
     * The converter still recurses into `dependentSchemas` map-shaped value
     * subschemas for keyword hygiene (#214), but that does not restore the
     * outer keyword's intended validation — hence this separate observability
     * warning. The Draft 07 equivalent (`if` / `then` / `else`) differs from
     * the `additionalProperties` / `required` advice in
     * {@see warnIfUsesUnsupportedKeywords()}, so the copy lives here rather
     * than folding these keywords into `DRAFT_2020_12_UNSUPPORTED_KEYS`.
     *
     * Called from `convertInPlace()`, so the warning fires for every schema
     * node the converter recurses into. A keyword buried inside a position
     * `convertInPlace()` deliberately does not visit — notably a list-shaped
     * `dependentSchemas` value, itself a spec defect skipped at the recursion
     * site — is not surfaced; that residual gap is defect-on-defect only.
     *
     * Warns once per keyword per process; dedup shares `$warnedKeywords`.
     *
     * @param array<string, mixed> $schema
     */
    private static function warnIfDependentKeywordsPresent(array $schema): void
    {
        foreach (['dependentSchemas', 'dependentRequired'] as $keyword) {
            if (!array_key_exists($keyword, $schema) || isset(self::$warnedKeywords[$keyword])) {
                continue;
            }

            self::$warnedKeywords[$keyword] = true;
            AdvisoryWarning::raise(
                sprintf(
                    "[OpenAPI Schema] '%s' is a Draft 2019-09 keyword that the JSON Schema Draft 07 validator opis uses internally does not register. The keyword will be ignored — your spec's property-dependency constraint is NOT being enforced. Rewrite it as a Draft 07 conditional using if/then/else (the `if` clause tests for the trigger property, the `then` clause carries the dependent requirement).",
                    $keyword,
                ),
            );
        }
    }

    /**
     * Drop `contentEncoding` (and the `contentMediaType` it qualifies) when
     * opis cannot decode the encoding (issue #980). opis' Draft 06/07 keyword
     * throws on such an encoding whenever a value reaches it, failing valid
     * bodies while the schema itself parses. Draft 07 lets an implementation
     * treat the content keywords as annotations (Validation §8.2), as
     * 2019-09 and 2020-12 always do, and a media type cannot be checked
     * against content that cannot be decoded. Under those later dialects opis
     * ignores the keywords anyway, so dropping them changes nothing there.
     * A non-string value is left for opis to reject as a schema error.
     *
     * @param array<string, mixed> $schema
     */
    private static function dropUndecodableContent(array &$schema): void
    {
        $encoding = $schema['contentEncoding'] ?? null;
        if (!is_string($encoding)) {
            return;
        }

        self::$contentEncodings ??= new ContentEncodingResolver();
        if (self::$contentEncodings->resolve(strtolower($encoding)) !== null) {
            return;
        }

        unset($schema['contentEncoding']);
        if (is_string($schema['contentMediaType'] ?? null)) {
            unset($schema['contentMediaType']);
        }
    }

    /**
     * Issue a one-shot E_USER_WARNING per format value when a schema
     * declares a `format` opis cannot validate. Without this, a typo like
     * `format: emial` (instead of `email`) silently passes against any
     * value — the user thinks they're enforcing email syntax but anything
     * goes.
     *
     * Three input shapes are distinguished:
     *
     * 1. `format` absent or empty string  → no warning (no constraint declared).
     * 2. `format` non-string (int / null / array)  → one-shot
     *    `format-malformed:<gettype>` warning. Per OAS 3.x §4.7 the value
     *    must be a string; a non-string value is a spec defect that opis
     *    would silently swallow without this guard.
     * 3. `format` string in {@see KNOWN_OPIS_FORMATS} or
     *    {@see ADVISORY_FORMATS} → no warning (validated, or advisory-by-
     *    design respectively).
     * 4. `format` string outside both lists → one-shot `format:<value>`
     *    silent-pass warning.
     *
     * Custom formats registered against opis at runtime are NOT detected by
     * this static check — users who extend opis's format set will see false
     * positives and must rename their format, suppress the warning, or
     * filter their error handler.
     *
     * @param array<string, mixed> $schema
     */
    private static function warnIfUnknownFormat(array $schema): void
    {
        if (!array_key_exists('format', $schema)) {
            return;
        }

        $format = $schema['format'];

        if (!is_string($format)) {
            $malformedKey = 'format-malformed:' . get_debug_type($format);
            if (isset(self::$warnedKeywords[$malformedKey])) {
                return;
            }

            self::$warnedKeywords[$malformedKey] = true;
            AdvisoryWarning::raise(
                sprintf(
                    "[OpenAPI Schema] 'format' must be a string per OAS 3.x §4.7, got %s. opis silently ignores non-string format values, so any constraint a non-string `format` was meant to express is NOT enforced. Fix the spec.",
                    get_debug_type($format),
                ),
            );

            return;
        }

        if ($format === '') {
            return;
        }

        if (in_array($format, self::KNOWN_OPIS_FORMATS, true)) {
            return;
        }

        if (in_array($format, self::ADVISORY_FORMATS, true)) {
            return;
        }

        $dedupKey = 'format:' . $format;
        if (isset(self::$warnedKeywords[$dedupKey])) {
            return;
        }

        self::$warnedKeywords[$dedupKey] = true;
        AdvisoryWarning::raise(
            sprintf(
                "[OpenAPI Schema] format '%s' is not in opis's known set; the validator will silently accept any value regardless of its content (opis returns pass for unrecognised formats independent of the data type). Common cause: a typo (e.g. 'emial' instead of 'email'). Validated formats: %s. The other names of the OpenAPI Format Registry (https://spec.openapis.org/registry/format/) are accepted without a check and without this warning.",
                $format,
                implode(', ', self::KNOWN_OPIS_FORMATS),
            ),
        );
    }

    /**
     * @param array<string, mixed> $schema
     * @param string[] $keys
     */
    private static function removeKeys(array &$schema, array $keys): void
    {
        foreach ($keys as $key) {
            unset($schema[$key]);
        }
    }
}
