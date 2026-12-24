<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const PHP_INT_MAX;
use const SORT_STRING;

use Opis\JsonSchema\Uri;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use SensitiveParameter;
use stdClass;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Internal\ExternalRefLoader;
use Studio\Gesso\Internal\HttpRefLoader;
use Studio\Gesso\Internal\JsonPointer;
use Studio\Gesso\Internal\OpenApiDocumentShapeNormalizer;
use Studio\Gesso\Internal\RemoteAuthorization;
use Studio\Gesso\Internal\SchemaCount;
use Studio\Gesso\OpenApiVersion;

use function array_diff_key;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function array_pop;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function get_debug_type;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;
use function max;
use function min;
use function parse_url;
use function rawurldecode;
use function rawurlencode;
use function realpath;
use function rtrim;
use function serialize;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpbrk;
use function strrpos;
use function substr;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class OpenApiRefResolver
{
    /**
     * Internal provenance attached to direct component-schema references in
     * `oneOf` / `anyOf`. Eager reference resolution otherwise erases the
     * component name needed for OpenAPI discriminator implicit mappings.
     */
    public const IMPLICIT_SCHEMA_NAME_EXTENSION = 'x-studio-gesso-implicit-schema-name';

    /**
     * Internal provenance attached to a substituted `$ref` target and to each
     * `components.schemas` entry: `[?string $file, string $pointer]`, where
     * the schema was declared before inlining, or `false` once a merge mixed
     * declarations. A list, not an object, because opis walks the object
     * values of unknown keywords as subschemas but skips the scalars in a
     * list. Read only when a schema violation is reported.
     */
    public const SCHEMA_ORIGIN_EXTENSION = 'x-studio-gesso-schema-origin';

    /**
     * Keys whose value is a map of USER-DEFINED names → entries — i.e. keys
     * inside this map are arbitrary strings the spec author chose, not OAS
     * keywords. The walker treats them just like the existing `properties`
     * carve-out: keys at this level are names, not directives, and the
     * opaque-key carve-out must NOT fire here (a schema named `default`
     * inside `components.schemas` is just a schema name, and a property
     * named `default` inside `properties` is just a property name).
     *
     * Includes the historical `properties` / `patternProperties` for which
     * the carve-out was originally introduced. Expanding the set covers the
     * other OAS-defined user-named maps so behavior is consistent across
     * all of them.
     *
     * @var list<string>
     */
    public const USER_NAMED_MAP_KEYS = [
        'properties',
        'patternProperties',
        '$defs',
        'dependentSchemas',
        'schemas',
        'responses',
        'parameters',
        'requestBodies',
        'headers',
        'securitySchemes',
        'links',
        'callbacks',
        'pathItems',
        'paths',
        'webhooks',
        'definitions',
    ];

    /**
     * `$ref` siblings that carry no validation weight. A Schema Object whose
     * only siblings are these validates identically with or without them, and
     * `summary` / `description` are exactly the siblings OAS 3.1 permits on a
     * Reference Object. Keeping the historical replace-the-node behavior for
     * them means the (very common) `{$ref, description}` node is not rewritten
     * for zero validation gain.
     *
     * @var list<string>
     */
    public const ANNOTATION_ONLY_SIBLING_KEYS = [
        'summary',
        'description',
        'title',
        '$comment',
        'deprecated',
        'example',
        'examples',
        'externalDocs',
        'xml',
    ];

    private const LEGACY_IMPLICIT_SCHEMA_NAME_EXTENSION = 'x-studio-openapi-contract-testing-implicit-schema-name';

    /**
     * Keys whose value is opaque user data per OpenAPI 3.x and JSON Schema —
     * a `$ref` literal nested under one of these keys is a data field, not a
     * Reference Object. The walker MUST NOT descend into them.
     *
     * The match is by key name only; the surrounding parent object's type is
     * not consulted. That works because wherever these keys legitimately
     * appear in a 3.x spec (Schema Object, Parameter Object, Header Object,
     * MediaType Object, Server Variable Object) their value is opaque sample
     * or default data. Spec-typed-as-string positions (e.g. Server Variable's
     * `default`) are unaffected — the carve-out is safe-by-default there
     * because a scalar value isn't an array and is never walked anyway; the
     * pinning test (`preserves_ref_key_inside_server_variable_default`)
     * exercises the malformed-but-array-shaped case to lock the structural
     * detection in place against future refactors.
     *
     * `examples` is handled separately because it is two-shaped: a list of
     * opaque values for the Schema Object 3.1 form, or a map of Example
     * Objects (which MAY themselves be Reference Objects) for the Parameter,
     * Header, MediaType, RequestBody, and Response forms.
     *
     * @var list<string>
     */
    private const ALWAYS_OPAQUE_KEYS = ['default', 'example', 'enum', 'const'];

    /**
     * Schema Object keywords whose value is a single subschema. `items` is
     * listed here for its 2020-12 / OAS 3.x shape; the Draft 07 tuple form
     * (`items: [ ... ]`) is detected by shape at the call site.
     *
     * @var list<string>
     */
    private const SUBSCHEMA_KEYS = [
        'not',
        'if',
        'then',
        'else',
        'items',
        'additionalItems',
        'contains',
        'additionalProperties',
        'propertyNames',
        'unevaluatedItems',
        'unevaluatedProperties',
        'contentSchema',
    ];

    /**
     * Schema Object keywords whose value is a list of subschemas.
     *
     * @var list<string>
     */
    private const SUBSCHEMA_LIST_KEYS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /**
     * Schema Object keywords whose value is a map of user-chosen names to
     * subschemas. Every entry is also in {@see self::USER_NAMED_MAP_KEYS}.
     *
     * @var list<string>
     */
    private const SUBSCHEMA_MAP_KEYS = [
        'properties',
        'patternProperties',
        'dependentSchemas',
        '$defs',
        'definitions',
    ];

    /**
     * Bounds that both sides may declare; two of them on the same value mean
     * the tighter one applies.
     *
     * @var list<string>
     */
    private const LOWER_BOUND_KEYS = [
        'minimum',
        'exclusiveMinimum',
        'minLength',
        'minItems',
        'minProperties',
        'minContains',
    ];

    private const UPPER_BOUND_KEYS = [
        'maximum',
        'exclusiveMaximum',
        'maxLength',
        'maxItems',
        'maxProperties',
        'maxContains',
    ];

    /**
     * The bounds whose value is a number rather than a non-negative integer.
     *
     * @var list<string>
     */
    private const NUMERIC_BOUND_KEYS = [
        'minimum',
        'exclusiveMinimum',
        'maximum',
        'exclusiveMaximum',
    ];

    /**
     * Walked `$ref` targets of the resolution in progress, keyed by
     * chain key, schema position and the context parts that steer the walk
     * (dialect declaration, source file). A target referenced N times is walked once
     * and every reference site shares the same array (copy-on-write) instead
     * of holding its own copy. Scoped to one {@see self::resolve()} call.
     *
     * Sound for cycle detection: a walk only completes when the target's ref
     * closure is acyclic, and any cycle through it throws on that first walk,
     * so a later site never needs the re-walk to detect one.
     *
     * @var array<string, array<array-key, mixed>>
     */
    private static array $walkMemo = [];

    /**
     * Schema targets being walked, by memo key, with how many targets enclose
     * each: a `$ref` to one of them leads back to itself. This, `$reached` and
     * `$open` are Tarjan's strongly connected components, run on the walk.
     * Scoped to one {@see self::resolve()} call.
     *
     * @var array<string, int>
     */
    private static array $walking = [];

    /** The outermost target being walked that the current one led back to. */
    private static int $reached = PHP_INT_MAX;

    /**
     * Walked targets that lead back to one still being walked, by memo key,
     * with the depth of that one. Empty in a document without a cycle.
     *
     * @var array<string, int>
     */
    private static array $open = [];

    /**
     * Targets a `$ref` led back to, by memo key. Scoped to one
     * {@see self::resolve()} call.
     *
     * @var array<string, RecursiveSchema>
     */
    private static array $recursive = [];

    /** @var array<string, true> names taken by {@see self::$recursive} */
    private static array $recursiveNames = [];

    /**
     * Embedded schema resources of each document of the resolution in
     * progress, keyed by source file: `ids` maps a resource's `$id` URI to its
     * pointer, `bases` the reverse. Scoped to one {@see self::resolve()} call.
     *
     * @var array<string, array{ids: array<string, string>, bases: array<string, string>}>
     */
    private static array $resourceIndexes = [];

    /**
     * {@see self::originFile()} of each document of the resolution in
     * progress, keyed by source file. Scoped to one {@see self::resolve()} call.
     *
     * @var array<string, ?string>
     */
    private static array $originFiles = [];

    /**
     * Each local ref root seen, canonicalized and ending in `/`, kept across
     * resolutions: the same root comes with every load, and `realpath()` is
     * most of the cost of naming a file. A root that did not exist is asked
     * again.
     *
     * @var array<string, string>
     */
    private static array $rootPrefixes = [];

    /**
     * Each distinct origin marker of the resolution in progress, so every
     * schema with the same origin shares one array. Scoped to one
     * {@see self::resolve()} call.
     *
     * @var array<string, array{?string, string}>
     */
    private static array $originMarkers = [];

    /**
     * Resolve every `$ref` entry in the spec in place and return the same
     * array. Any structural problem with a `$ref` throws
     * `InvalidOpenApiSpecException` so users get one actionable error at
     * load time instead of a cryptic opis failure surfacing deep inside
     * validation. See `InvalidOpenApiSpecReason` for the exhaustive list of
     * failure categories produced here.
     *
     * The input array is mutated: on a successful resolve the returned value
     * is the same array with `$ref` nodes substituted. On throw, the partially
     * mutated state is discarded at the caller (`OpenApiSpecLoader::load()`
     * only caches the result after `resolve()` returns cleanly).
     *
     * Pass `$sourceFile` (the absolute path of the spec file being loaded)
     * to enable resolution of external `$ref` targets located on the local
     * filesystem (e.g. `./schemas/pet.yaml`). When `$sourceFile` is `null`,
     * any **filesystem-relative** `$ref` triggers `LocalRefRequiresSourceFile`.
     * HTTP(S) refs are dispatched via `$httpClient` regardless of `$sourceFile`.
     *
     * Pass `$httpClient` + `$requestFactory` (PSR-18 / PSR-17),
     * `$allowRemoteRefs: true`, and at least one exact host in
     * `$allowedRemoteRefHosts` to permit HTTP(S) `$ref` resolution.
     * Without both, HTTP refs throw `RemoteRefDisallowed` (flag off) or
     * `HttpClientNotConfigured` (flag on but client/factory missing).
     * `file://` URLs are always rejected to keep path-resolution rules
     * predictable.
     *
     * @param array<string, mixed> $spec
     * @param list<string> $allowedRemoteRefHosts exact hosts allowed for HTTP(S) refs
     * @param int $maxRemoteRefBytes maximum response bytes read per remote document; must be positive
     * @param list<string> $allowedLocalRefRoots canonical filesystem roots local refs may read from
     * @param array<string, array<string, mixed>|bool> $preloadedDocuments already-verified external
     *                                                                     documents keyed by canonical identifier; seeds the
     *                                                                     per-resolution cache so refs to them never refetch
     *
     * @return array<string, mixed>
     *
     * @throws InvalidOpenApiSpecException when a `$ref` cannot be resolved
     */
    public static function resolve(
        array $spec,
        ?string $sourceFile = null,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        bool $allowRemoteRefs = false,
        array $allowedRemoteRefHosts = [],
        int $maxRemoteRefBytes = OpenApiSpecLoader::DEFAULT_MAX_REMOTE_REF_BYTES,
        array $allowedLocalRefRoots = [],
        ?RemoteAuthorization $remoteAuthorization = null,
        array $preloadedDocuments = [],
    ): array {
        // OpenApiSpecLoader::configure() catches this earlier with an
        // InvalidArgumentException; this guard is for callers that
        // construct the resolver directly. Surface as the same reason
        // the per-ref path would fire so consumers can branch on a
        // single enum case.
        if ($allowRemoteRefs && ($httpClient === null || $requestFactory === null)) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::HttpClientNotConfigured,
                'OpenApiRefResolver::resolve(): allowRemoteRefs requires both '
                . 'a PSR-18 ClientInterface and a PSR-17 RequestFactoryInterface.',
            );
        }

        if ($allowRemoteRefs && $allowedRemoteRefHosts === []) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::RemoteRefHostDisallowed,
                'OpenApiRefResolver::resolve(): allowRemoteRefs requires at least one exact host '
                . 'in $allowedRemoteRefHosts.',
            );
        }

        if ($allowRemoteRefs && $maxRemoteRefBytes < 1) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::RemoteRefFetchFailed,
                'OpenApiRefResolver::resolve(): $maxRemoteRefBytes must be greater than zero.',
            );
        }

        $schemaDeclaration = self::documentDeclaration($spec);

        try {
            $version = OpenApiVersion::fromSpec($spec);
        } catch (InvalidOpenApiSpecException) {
            // Bare fragments have no OpenAPI version to confer on targets.
            $version = OpenApiVersion::V3_0;
        }

        // After the guard above, allowRemoteRefs:true implies non-null
        // client + factory.
        $context = $allowRemoteRefs
            ? RefResolutionContext::withRemoteRefs(
                $httpClient,
                $requestFactory,
                $allowedRemoteRefHosts,
                $sourceFile,
                $maxRemoteRefBytes,
                $allowedLocalRefRoots,
                $remoteAuthorization,
                $schemaDeclaration,
                $version,
            )
            : RefResolutionContext::filesystemOnly($sourceFile, $allowedLocalRefRoots, $schemaDeclaration, $version);

        // $root is a frozen snapshot used for pointer lookups. PHP array
        // copy-on-write keeps it untouched as we mutate $spec via $node refs.
        $root = $spec;
        // Per-resolution external file/URL cache, keyed by canonical absolute
        // path or canonical URL. Sibling refs into the same target decode it
        // once. Callers may seed it with already-verified documents (the
        // remote entry document and its SHA-256 pin) so a ref back to a
        // seeded identifier never triggers an unverified refetch.
        $documentCache = $preloadedDocuments;
        // Saved and restored so a re-entrant resolve() cannot see or clobber
        // the outer resolution's memo.
        $outerMemo = self::$walkMemo;
        $outerWalking = self::$walking;
        $outerRecursive = self::$recursive;
        $outerRecursiveNames = self::$recursiveNames;
        $outerReached = self::$reached;
        $outerOpen = self::$open;
        $outerIndexes = self::$resourceIndexes;
        $outerOriginFiles = self::$originFiles;
        $outerOriginMarkers = self::$originMarkers;
        self::$walkMemo = [];
        self::$walking = [];
        self::$recursive = [];
        self::$recursiveNames = [];
        self::$reached = PHP_INT_MAX;
        self::$open = [];
        self::$resourceIndexes = [];
        self::$originFiles = [];
        self::$originMarkers = [];

        try {
            self::walk($spec, $root, [], false, $context, $documentCache);
            self::markComponentSchemas($spec, $context);
            $checked = [];
            foreach (self::$recursive as $recursive) {
                // Unnamed below an `x-` field, which no validator reads.
                if ($recursive->name === '') {
                    continue;
                }
                if (!isset($checked[$recursive->name])) {
                    self::assertReachesAnotherValue($recursive, $checked, []);
                }
                $recursive->resolveTo(OpenApiDocumentShapeNormalizer::normalizeSchema($recursive->schema()));
            }
        } finally {
            self::$walkMemo = $outerMemo;
            self::$walking = $outerWalking;
            self::$recursive = $outerRecursive;
            self::$recursiveNames = $outerRecursiveNames;
            self::$reached = $outerReached;
            self::$open = $outerOpen;
            self::$resourceIndexes = $outerIndexes;
            self::$originFiles = $outerOriginFiles;
            self::$originMarkers = $outerOriginMarkers;
        }

        return $spec;
    }

    /**
     * Resolve a local JSON Pointer (`#/...` form) against an already-loaded,
     * fully-resolved root document and return `[found, value]`.
     *
     * Public seam over the private {@see self::lookup()} so other components
     * that need pointer resolution — notably {@see OpenApiSchemaConverter}
     * lowering `discriminator.mapping` (Issue #262) — reuse the exact same
     * segment-unescape rules (`~0` / `~1`, percent-decode) instead of
     * re-implementing them and drifting. `found=false` distinguishes a
     * missing segment from a literal `null` leaf.
     *
     * @param array<string, mixed> $root
     *
     * @return array{0: bool, 1: mixed}
     */
    public static function resolvePointer(string $pointer, array $root): array
    {
        return self::lookup($pointer, $root);
    }

    /**
     * Escape a single path segment for embedding in a JSON Pointer — the
     * inverse of {@see self::unescapePointerSegment()}. `~` must be encoded
     * before `/` so a literal `/` does not turn into `~1` and then have its
     * `~` re-encoded. Used to build `#/components/schemas/{name}` from the
     * OAS discriminator-mapping bare-name shorthand, where `{name}` may
     * (exotically) contain `~` or `/`.
     */
    public static function escapePointerSegment(string $segment): string
    {
        $segment = str_replace('~', '~0', $segment);

        return str_replace('/', '~1', $segment);
    }

    /**
     * Inverse of {@see self::escapePointerSegment()}: `~1` must be decoded
     * before `~0` so a literal `~1` stored in the key round-trips correctly.
     */
    public static function unescapePointerSegment(string $segment): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $segment);
    }

    /**
     * Minimal RFC 3986 reference resolution: combine a relative `$ref`
     * with an HTTP(S) base URL. Handles absolute paths (`/foo`),
     * dot-segment normalisation (`./`, `../`), and falls back to the
     * raw ref when it's already an absolute URL.
     *
     * Not a full RFC 3986 implementation — query strings and fragments
     * on the base URL are dropped before joining (matches what spec
     * authors expect when their base is a JSON document URL). For
     * pathological inputs the result is whatever `parse_url` produces;
     * tests pin the common cases.
     */
    public static function resolveRelativeUrl(string $baseUrl, string $relativeRef): string
    {
        if (str_starts_with($relativeRef, 'http://') || str_starts_with($relativeRef, 'https://')) {
            return $relativeRef;
        }

        $baseParts = parse_url($baseUrl);
        if ($baseParts === false || !isset($baseParts['scheme'], $baseParts['host'])) {
            return $relativeRef;
        }

        $scheme = $baseParts['scheme'];
        // RFC 3986 §5.2.2: a network-path reference (`//host/x`) keeps only the base scheme.
        if (str_starts_with($relativeRef, '//')) {
            return $scheme . ':' . $relativeRef;
        }

        $host = $baseParts['host'];
        $port = isset($baseParts['port']) ? ':' . $baseParts['port'] : '';
        $userInfo = isset($baseParts['user'])
            ? $baseParts['user'] . (isset($baseParts['pass']) ? ':' . $baseParts['pass'] : '') . '@'
            : '';

        $authority = $userInfo . $host . $port;

        if (str_starts_with($relativeRef, '/')) {
            return sprintf('%s://%s%s', $scheme, $authority, $relativeRef);
        }

        $basePath = $baseParts['path'] ?? '/';
        // An empty-path reference (`?q`, `#f`, ``) keeps the base path, and the base query unless it brings its own.
        if ($relativeRef === '' || $relativeRef[0] === '?' || $relativeRef[0] === '#') {
            $baseQuery = isset($baseParts['query']) && !str_starts_with($relativeRef, '?') ? '?' . $baseParts['query'] : '';

            return sprintf('%s://%s%s%s%s', $scheme, $authority, $basePath, $baseQuery, $relativeRef);
        }

        $baseDir = self::dirnameUrl($basePath);

        // Dot-segment removal applies to the path only, never to a query or fragment.
        $pathLength = strcspn($relativeRef, '?#');
        $normalised = self::normaliseDotSegments($baseDir . '/' . substr($relativeRef, 0, $pathLength));

        return sprintf('%s://%s%s%s', $scheme, $authority, $normalised, substr($relativeRef, $pathLength));
    }

    /**
     * Apply RFC 3986 §5.2.4 dot-segment removal. Implemented inline
     * (rather than reaching for a library) because the rules are short
     * and the surface area we hit is narrow: relative `./pet.yaml`,
     * `../shared/error.json`, and combinations. Edge cases like a leading
     * `..` past the root collapse to root, matching browser behaviour.
     */
    public static function normaliseDotSegments(string $path): string
    {
        $segments = explode('/', $path);
        $resolved = [];
        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($resolved);
            } elseif ($segment !== '.' && $segment !== '') {
                $resolved[] = $segment;
            }
        }

        return '/' . implode('/', $resolved);
    }

    /**
     * @param array<mixed> $child
     *
     * @return array{bool, bool} whether the child itself or its entries are schemas
     */
    public static function subschemaPosition(int|string $key, array $child): array
    {
        if (in_array($key, self::SUBSCHEMA_MAP_KEYS, true) || in_array($key, self::SUBSCHEMA_LIST_KEYS, true)) {
            return [false, true];
        }

        if (in_array($key, self::SUBSCHEMA_KEYS, true)) {
            // Draft 07 tuple form: `items` may hold a list of subschemas.
            return array_is_list($child) ? [false, true] : [true, false];
        }

        return [false, false];
    }

    /**
     * Fold a resolved `$ref` target and the siblings that accompanied the
     * `$ref` into one Schema Object.
     *
     * A schema object ANDs its keywords, so every target keyword the siblings
     * do not also declare merges in flat. That matters well beyond tidiness:
     * `type`, `items`, and `properties` are read at the top level by parameter
     * coercion, query-style splitting, and form decoding, and `readOnly` /
     * `writeOnly` are enforced from the property schema's own top level.
     * Burying them under an `allOf` silently disables all of it.
     *
     * A keyword both sides declare is merged by its own semantics — property
     * maps merge per name, `required` unions, bounds tighten, and an identical
     * declaration collapses to one. It cannot simply be lifted out into a
     * branch of its own: keywords in a schema object work on each other, so
     * moving a lone `if` away from its `then`, or a lone
     * `unevaluatedProperties` away from the `properties` it reads, changes what
     * the schema means. When a collision has no meaning-preserving merge, the
     * two sides are separated by `allOf`. A referring unevaluated keyword
     * must remain outside that branch to read annotations from the target.
     *
     * Some disjoint keywords interact too. A side that constrains
     * additional properties reaches across to
     * the property names *only the other side* declares. See
     * {@see self::closesOverTheOthersProperties()}.
     *
     * A target declaring its own `$schema` is a schema resource with a dialect
     * of its own. Merging would put the *siblings* under that dialect, so
     * unless it is the same dialect the referring schema is read under, the
     * target is applied whole as a branch — `TypeCoercer` reads through
     * `allOf`, so the parameter coercion that depends on its `type` still
     * works.
     *
     * @param array<int|string, mixed> $target
     * @param array<int|string, mixed> $siblings
     *
     * @return array<int|string, mixed>
     */
    public static function mergeRefSiblings(array $target, array $siblings, ?string $dialect): array
    {
        if (
            !self::isJsonObject($target) ||
            !self::isJsonObject($siblings) ||
            self::hasMalformedAllOf($target) ||
            self::hasMalformedAllOf($siblings) ||
            self::declaresForeignDialect($target, $dialect)
        ) {
            // Also the malformed-`allOf` route: it must stay exactly where the
            // author wrote it so the validator still rejects it loudly instead
            // of being folded into a merged branch list.
            return self::applyAsBranch($target, $siblings);
        }

        // Only the referring schema reads annotations from both sides.
        // A target's unevaluated keyword cannot see outside its resource.
        if (
            self::wouldExtendEvaluatedMembers($target, $siblings) ||
            (
                (self::readsEvaluatedMembers($target) || self::readsEvaluatedMembers($siblings)) &&
                (self::joinsAdjacentKeywords($target, $siblings) || self::joinsAdjacentKeywords($siblings, $target))
            )
        ) {
            return self::applyAsBranch($target, $siblings);
        }

        if (
            self::closesOverTheOthersProperties($target, $siblings) ||
            self::closesOverTheOthersProperties($siblings, $target)
        ) {
            return self::applySiblingsAsBranch($target, $siblings);
        }

        // A flat merge mixes both sides, here and in every member merged
        // below it. Applied as a branch above, the target stays intact and
        // keeps its origin.
        unset($target[self::SCHEMA_ORIGIN_EXTENSION], $siblings[self::SCHEMA_ORIGIN_EXTENSION]);

        // Disjoint keys, so `+` is a plain union.
        $merged = $target + array_diff_key($siblings, $target);

        foreach (array_intersect_key($siblings, $target) as $keyword => $siblingValue) {
            if ($keyword === 'allOf') {
                // Branch lists are independent applicators; concatenated below.
                continue;
            }

            [$mergeable, $value] = self::mergeKeyword((string) $keyword, $target[$keyword], $siblingValue, $dialect);
            if (!$mergeable) {
                return self::applySiblingsAsBranch($target, $siblings);
            }

            $merged[$keyword] = $value;
        }

        $branches = [...self::allOfBranches($target), ...self::allOfBranches($siblings)];
        if ($branches !== []) {
            $merged['allOf'] = $branches;
        }

        return $merged;
    }

    /**
     * A discriminator mapping reads its subtypes straight from the resolved
     * `components.schemas`, not through a `$ref`, so each entry names itself.
     * An entry that was itself a `$ref` keeps the origin of its target.
     *
     * @param array<string, mixed> $spec
     */
    private static function markComponentSchemas(array &$spec, RefResolutionContext $context): void
    {
        if (!is_array($spec['components'] ?? null) || !is_array($spec['components']['schemas'] ?? null)) {
            return;
        }

        $file = self::originFile($context);
        foreach ($spec['components']['schemas'] as $name => &$schema) {
            if (is_array($schema) && $schema !== [] && !array_is_list($schema)) {
                $schema[self::SCHEMA_ORIGIN_EXTENSION] ??= self::originMarker($file, '/components/schemas/' . self::escapePointerSegment((string) $name));
            }
        }
        unset($schema);
    }

    /**
     * The document a schema was declared in, as `SchemaOrigin::$file`
     * reports it: relative to the local ref root that holds it, or the
     * redacted URL. `null` when there is no source file or no root holds it.
     */
    private static function originFile(RefResolutionContext $context): ?string
    {
        $source = $context->sourceFile;
        if ($source === null) {
            return null;
        }

        if (array_key_exists($source, self::$originFiles)) {
            return self::$originFiles[$source];
        }

        $file = null;
        if (str_starts_with($source, 'http://') || str_starts_with($source, 'https://')) {
            $file = HttpRefLoader::redactSensitiveUrlData($source);
        } else {
            $normalized = str_replace('\\', '/', $source);
            foreach ($context->allowedLocalRefRoots as $root) {
                $prefix = self::$rootPrefixes[$root] ?? null;
                if ($prefix === null) {
                    $canonical = realpath($root);
                    if ($canonical === false) {
                        continue;
                    }
                    $prefix = self::$rootPrefixes[$root] = rtrim(str_replace('\\', '/', $canonical), '/') . '/';
                }
                if (str_starts_with($normalized, $prefix)) {
                    $file = substr($normalized, strlen($prefix));

                    break;
                }
            }
        }

        return self::$originFiles[$source] = $file;
    }

    /** @return array{?string, string} */
    private static function originMarker(?string $file, string $pointer): array
    {
        // A file is never `''`, so the key cannot confuse a null file with one.
        return self::$originMarkers[$file . "\0" . $pointer] ??= [$file, $pointer];
    }

    /**
     * A `#/...` reference's pointer in RFC 6901 form, without the `#`: each
     * segment decoded the way {@see self::lookup()} reads it, then escaped.
     */
    private static function originPointer(string $internalRef): string
    {
        // Without `~` or `%` every segment decodes and escapes to itself.
        if (strpbrk($internalRef, '~%') === false) {
            return substr($internalRef, 1);
        }

        return implode('/', array_map(
            static fn(string $segment): string => self::escapePointerSegment(self::decodePointerSegment($segment)),
            explode('/', substr($internalRef, 1)),
        ));
    }

    /**
     * The document's *effective* JSON Schema dialect, which is what decides
     * whether `$ref` siblings apply — not the OAS version: an OAS 3.1/3.2
     * document may declare `jsonSchemaDialect: draft-07`, and Draft 06/07
     * require every other member of a `$ref` object to be ignored. A Schema
     * Object declaring its own `$schema` re-decides this for its own subtree
     * — see {@see self::walk()}.
     *
     * @see https://spec.openapis.org/oas/v3.0.3#reference-object
     *
     * @param array<string, mixed> $spec
     */
    private static function documentDialect(array $spec): ?string
    {
        try {
            return OpenApiSchemaDialect::fromSpec($spec, OpenApiVersion::fromSpec($spec));
        } catch (InvalidOpenApiSpecException) {
            // Hand-built fragments handed straight to the resolver carry no
            // `openapi` field, and a malformed `jsonSchemaDialect` is the
            // converter's error to raise, not the resolver's. Either way, keep
            // the historical replace-the-node behavior.
            return null;
        }
    }

    /**
     * The schema resource that governs the pointer a `$ref` names: the context
     * its target is walked under, plus that resource's `$schema` declaration so
     * substitution can re-attach it. Jumping straight to the target skips every
     * embedded resource on the way down, so the document's own dialect would
     * otherwise govern a target sitting inside, say, a Draft 07 resource. The
     * target's own `$schema` is left to {@see self::walk()}, which only honours
     * it in a Schema Object position.
     *
     * The pointer is resolved against the document, so the *referring* schema's
     * resource has no say either: a `#/...` ref out of an embedded Draft 07
     * resource lands back under the document's dialect unless an ancestor of
     * the target says otherwise. Hence starting from the document's own.
     *
     * @see https://json-schema.org/draft/2020-12/json-schema-core#name-schema-resources
     *
     * @param array<string, mixed> $root
     *
     * @return array{0: RefResolutionContext, 1: array<string, mixed>}
     */
    private static function enclosingResource(
        array $root,
        string $internalRef,
        RefResolutionContext $context,
    ): array {
        $declaration = self::documentDeclaration($root);
        $pointer = substr($internalRef, 2);

        if ($pointer !== '') {
            $segments = explode('/', $pointer);
            // The last segment is the target itself, not an ancestor.
            array_pop($segments);

            $node = $root;
            foreach ($segments as $segment) {
                $segment = self::decodePointerSegment($segment);
                if (!is_array($node) || !array_key_exists($segment, $node)) {
                    break;
                }

                $node = $node[$segment];
                if (is_array($node) && array_key_exists('$schema', $node)) {
                    $declaration = ['$schema' => $node['$schema']];
                }
            }
        }

        return [self::dialectContext($declaration, $context), $declaration];
    }

    /**
     * The `$schema` a document root states for itself: literally for a JSON
     * Schema file, or derived from `jsonSchemaDialect` / the OAS version for an
     * OpenAPI one. `[]` when it states neither.
     *
     * @param array<string, mixed> $root
     *
     * @return array<string, mixed>
     */
    private static function documentDeclaration(array $root): array
    {
        if (array_key_exists('$schema', $root)) {
            return ['$schema' => $root['$schema']];
        }

        if (array_key_exists('openapi', $root)) {
            $dialect = self::documentDialect($root);

            return $dialect === null ? [] : ['$schema' => $dialect];
        }

        return [];
    }

    /**
     * Put a `$schema` declaration into force. A document that declares none
     * inherits the caller's. The declaration is carried whole: a value that is
     * not a URI string names no dialect anything can read — see
     * {@see RefResolutionContext::declaresUnreadableDialect()} — but it still
     * has to reach the converter that rejects it.
     *
     * @param array<string, mixed> $declaration
     */
    private static function dialectContext(array $declaration, RefResolutionContext $context): RefResolutionContext
    {
        return array_key_exists('$schema', $declaration)
            ? $context->withSchemaDeclaration($declaration)
            : $context;
    }

    /**
     * Substitution lifts the target out of the resource that governed it, so a
     * dialect it only *inherited* would be lost — and everything downstream
     * would then read it under the dialect in force at the reference site. A
     * Draft 07 tuple `items: [ ... ]` pulled into a 2020-12 document is the
     * loud case: `items` there takes a single schema, and a valid spec is
     * rejected. Re-attach the resource's own `$schema` declaration to the
     * substituted schema so it stays a resource of its own — verbatim, so a
     * malformed one still reaches the converter that rejects it instead of
     * disappearing along with the resource it was written on.
     *
     * @param array<int|string, mixed> $target
     * @param array<string, mixed> $declaration
     *
     * @return array<int|string, mixed>
     */
    private static function preserveResourceDialect(
        array $target,
        array $declaration,
        RefResolutionContext $context,
        bool $targetIsSchema,
    ): array {
        if (!$targetIsSchema || !array_key_exists('$schema', $declaration) || !self::isJsonObject($target)) {
            return $target;
        }

        $declared = $declaration['$schema'];
        if (!is_string($declared) || !OpenApiSchemaDialect::isSupported($declared)) {
            // A declaration naming no readable dialect is a spec error, and the
            // converter has to see it wherever the target is referenced from —
            // the resource it was written on may never be converted itself.
            return self::underDeclaration($target, $declaration);
        }

        if (array_key_exists('$schema', $target)) {
            // The target is a resource root in its own right, so the enclosing
            // readable dialect does not govern it.
            return $target;
        }

        // Inside a resource whose own dialect cannot be read, no boundary can
        // be asserted either — and stamping one would turn the target into a
        // resource of its own, shielding the reference site from the
        // declaration the converter has to reject.
        if ($context->declaresUnreadableDialect()) {
            return $target;
        }

        $dialect = $context->schemaDialect();

        // No boundary crossed when the reference site already reads it this way.
        return $dialect !== null && OpenApiSchemaDialect::sameDialect($declared, $dialect)
            ? $target
            : $target + $declaration;
    }

    /**
     * Put a schema under a `$schema` declaration. A target that already
     * declares one is a resource root of its own, so the two cannot share an
     * object: the declaration goes on a wrapper holding the target as its only
     * branch, which keeps both readable.
     *
     * @param array<int|string, mixed> $target
     * @param array<string, mixed> $declaration
     *
     * @return array<int|string, mixed>
     */
    private static function underDeclaration(array $target, array $declaration): array
    {
        return array_key_exists('$schema', $target)
            ? $declaration + ['allOf' => [$target]]
            : $target + $declaration;
    }

    /**
     * Return the `$ref` siblings that must be applied alongside the resolved
     * target, or `null` when the node resolves by plain replacement.
     *
     * @param array<int|string, mixed> $node
     *
     * @return null|array<int|string, mixed>
     */
    private static function refSiblingsToApply(array $node, bool $enabled): ?array
    {
        if (!$enabled) {
            return null;
        }

        unset($node['$ref']);

        foreach ($node as $key => $ignored) {
            // OAS specification extensions carry no validation semantics and
            // JSON Schema ignores unknown keywords outright, so `{$ref, x-…}`
            // — the shape most generated 3.1 specs produce — must not be
            // dragged off the plain-substitution path.
            if (is_string($key) && str_starts_with($key, 'x-')) {
                continue;
            }

            if (!in_array($key, self::ANNOTATION_ONLY_SIBLING_KEYS, true)) {
                return $node;
            }
        }

        return null;
    }

    /**
     * True when the target is a schema resource under a JSON Schema dialect
     * other than the one the referring schema is read under. A target that
     * simply restates the referrer's dialect declares no boundary worth
     * keeping; anything else does, because the two sides would otherwise end
     * up in one schema object with only one `$schema` to read it by.
     *
     * @param array<int|string, mixed> $target
     */
    private static function declaresForeignDialect(array $target, ?string $dialect): bool
    {
        if (!array_key_exists('$schema', $target)) {
            return false;
        }

        $declared = $target['$schema'];

        return !is_string($declared) ||
            $dialect === null ||
            !OpenApiSchemaDialect::sameDialect($declared, $dialect);
    }

    /**
     * Merge one keyword both sides declare. Returns `[mergeable, value]`;
     * `mergeable` false means no single declaration expresses both, and the
     * caller has to keep the two schema objects apart.
     *
     * @return array{0: bool, 1: mixed}
     */
    private static function mergeKeyword(string $keyword, mixed $target, mixed $sibling, ?string $dialect): array
    {
        // Identical declarations — the same `type`, the same
        // `unevaluatedProperties: false` restated by the reference — collapse
        // to one whatever the keyword is.
        if ($target === $sibling) {
            return [true, $target];
        }

        // Maps of subschemas: entries are independent, and two schemas for the
        // same name apply to the same instance location, so they merge the way
        // a $ref and its siblings do.
        if (in_array($keyword, self::SUBSCHEMA_MAP_KEYS, true)) {
            if (!self::isJsonObject($target) || !self::isJsonObject($sibling)) {
                return [false, null];
            }

            $merged = $target;
            foreach ($sibling as $name => $schema) {
                if (!array_key_exists($name, $target)) {
                    $merged[$name] = $schema;
                    continue;
                }

                [$mergeable, $value] = self::mergeSubschemas($target[$name], $schema, $dialect);
                if (!$mergeable) {
                    return [false, null];
                }

                $merged[$name] = $value;
            }

            return [true, $merged];
        }

        // Both lists of names apply, so the union is exactly both. Only when
        // both are well-formed: `required: [1]` deduped against `['1']` under
        // loose comparison, quietly dropping the element the validator would
        // have reported.
        if ($keyword === 'required' && self::isUniqueStringList($target) && self::isUniqueStringList($sibling)) {
            return [true, array_values(array_unique([...$target, ...$sibling], SORT_STRING))];
        }

        // Two bounds on the same value: the tighter one is the effective one.
        // Only when both are well-formed for their keyword — folding a
        // malformed `minLength: "3"` into a valid bound would turn a spec the
        // validator rejects into one it accepts.
        if ((is_float($target) || is_float($sibling)) && in_array($keyword, SchemaCount::KEYWORDS, true)) {
            $target = SchemaCount::normalize($target);
            $sibling = SchemaCount::normalize($sibling);
        }
        $lower = in_array($keyword, self::LOWER_BOUND_KEYS, true);
        if (
            ($lower || in_array($keyword, self::UPPER_BOUND_KEYS, true)) &&
            self::isWellFormedBound($keyword, $target) &&
            self::isWellFormedBound($keyword, $sibling)
        ) {
            return [true, $lower ? max($target, $sibling) : min($target, $sibling)];
        }

        return [false, null];
    }

    /** @param array<int|string, mixed> $schema */
    private static function readsEvaluatedMembers(array $schema): bool
    {
        return isset($schema['unevaluatedProperties']) || isset($schema['unevaluatedItems']);
    }

    /**
     * Flattening would give a keyword a partner in a different schema.
     * For example, a standalone minContains cannot change a referenced
     * contains, and prefixItems only shifts the start of adjacent items.
     *
     * @param array<int|string, mixed> $schema
     * @param array<int|string, mixed> $other
     */
    private static function joinsAdjacentKeywords(array $schema, array $other): bool
    {
        return (isset($schema['if']) && (isset($other['then']) || isset($other['else']))) ||
            (isset($schema['contains']) && (isset($other['minContains']) || isset($other['maxContains']))) ||
            isset($schema['items'], $other['prefixItems']);
    }

    /**
     * Could flattening make a previously unevaluated member appear evaluated?
     * Only applicators at this instance location can contribute (Core §11).
     *
     * @param array<int|string, mixed> $schema
     * @param array<int|string, mixed> $other
     */
    private static function wouldExtendEvaluatedMembers(array $schema, array $other): bool
    {
        $object = ($schema['unevaluatedProperties'] ?? true) !== true;
        $array = ($schema['unevaluatedItems'] ?? true) !== true;
        if (!$object && !$array) {
            return false;
        }

        foreach ($other as $keyword => $value) {
            if (isset($schema[$keyword]) && $schema[$keyword] === $value) {
                continue;
            }
            if (match ($keyword) {
                'properties', 'patternProperties', 'additionalProperties', 'dependentSchemas', 'dependencies', 'unevaluatedProperties' => $object,
                'items', 'prefixItems', 'contains', 'unevaluatedItems' => $array,
                'allOf', 'anyOf', 'oneOf', 'if', 'then', 'else', '$dynamicRef' => true,
                default => false,
            }) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when `$closed` constrains the property names `$other` declares and
     * it does not.
     *
     * `additionalProperties` is not annotation-based: it applies to every name
     * *its own adjacent* `properties` / `patternProperties` do not match. In
     * the in-place reading the two sides keep their own, so a name only the
     * other side declares is still subject to it — folding the names into one
     * object exempts them. With `additionalProperties: false` that turns a
     * schema nothing can satisfy (a name required on one side and forbidden by
     * the other) into one that accepts the union, silently and in the
     * over-accepting direction. Neither side declares the keyword the other
     * one does, so there is no collision for {@see self::mergeKeyword()} to
     * catch; the check has to be cross-keyword.
     *
     * `unevaluatedProperties` has its own, directional check in
     * {@see self::wouldExtendEvaluatedMembers()}.
     *
     * @see https://json-schema.org/draft/2020-12/json-schema-core#name-additionalproperties
     *
     * @param array<int|string, mixed> $closed
     * @param array<int|string, mixed> $other
     */
    private static function closesOverTheOthersProperties(array $closed, array $other): bool
    {
        if (($closed['additionalProperties'] ?? true) === true) {
            return false;
        }

        // A `patternProperties` key matches by regex, so a pattern only the
        // other side declares widens what gets past the constraint the same
        // way a name does. Comparing the patterns literally is the
        // conservative reading — an unmatched one falls back to the branch,
        // which is meaning-preserving either way.
        foreach (['properties', 'patternProperties'] as $keyword) {
            $declared = self::isJsonObject($closed[$keyword] ?? null) ? $closed[$keyword] : [];
            $others = self::isJsonObject($other[$keyword] ?? null) ? $other[$keyword] : [];

            foreach ($others as $name => $ignored) {
                if (!array_key_exists($name, $declared)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a bound is well-formed for its keyword: `minimum` and friends
     * take any number, the size bounds a non-negative integer. `is_numeric()`
     * is not enough — it also accepts numeric strings.
     *
     * @see https://json-schema.org/draft/2020-12/json-schema-validation#name-validation-keywords-for-num
     */
    private static function isWellFormedBound(string $keyword, mixed $bound): bool
    {
        if (in_array($keyword, self::NUMERIC_BOUND_KEYS, true)) {
            return is_int($bound) || is_float($bound);
        }

        return is_int($bound) && $bound >= 0;
    }

    /**
     * Combine two schemas that constrain the same instance location — the two
     * `properties.foo` entries a `$ref` and its siblings both declare, say.
     * Returns `[mergeable, value]` like {@see self::mergeKeyword()}.
     *
     * Boolean schemas are the absorbing and identity elements of that AND:
     * `false` accepts nothing, so it wins outright, and `true` constrains
     * nothing, so it drops out. Letting the sibling overwrite instead — what a
     * plain map merge does — would re-open with `true` a property the target
     * had closed with `false`.
     *
     * @see https://json-schema.org/draft/2020-12/json-schema-core#name-boolean-json-schemas
     *
     * @return array{0: bool, 1: mixed}
     */
    private static function mergeSubschemas(mixed $target, mixed $sibling, ?string $dialect): array
    {
        // Anything that is not a schema at all has to reach the validator as
        // written, so the whole merge stands down rather than pick a side.
        if (!self::isSchemaShaped($target) || !self::isSchemaShaped($sibling)) {
            return [false, null];
        }

        if ($target === false || $sibling === false) {
            return [true, false];
        }

        if ($target === true) {
            return [true, $sibling];
        }

        if ($sibling === true) {
            return [true, $target];
        }

        // Both are arrays: isSchemaShaped() has ruled everything else out.
        // Two declarations of properties.foo are peers. Neither reads the
        // other's annotations, even though the enclosing $ref is in place.
        if (self::wouldExtendEvaluatedMembers((array) $sibling, (array) $target)) {
            return [false, null];
        }

        return [true, self::mergeRefSiblings((array) $target, (array) $sibling, $dialect)];
    }

    /**
     * A schema is a JSON object or a boolean. A malformed `[{…}]` merged as
     * one would have its entries read as the keywords `0`, `1`, … — unknown
     * keywords, which JSON Schema ignores, so the spec error disappears.
     */
    private static function isSchemaShaped(mixed $schema): bool
    {
        return is_bool($schema) || self::isJsonObject($schema);
    }

    /**
     * A decoded JSON object — what both a Schema Object and a map of them
     * have to be. `{}` and `[]` are the same array after decoding, so an
     * empty one counts; a non-empty list is a JSON array and neither.
     */
    private static function isJsonObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * Whether a value is a well-formed `required` list: unique strings. Under
     * `SORT_REGULAR` a malformed `[1]` compares equal to a valid `['1']`, so a
     * union would silently repair it — as it would a list with duplicates.
     *
     * @phpstan-assert-if-true list<string> $names
     */
    private static function isUniqueStringList(mixed $names): bool
    {
        if (!is_array($names) || !array_is_list($names)) {
            return false;
        }

        foreach ($names as $name) {
            if (!is_string($name)) {
                return false;
            }
        }

        return count($names) === count(array_unique($names, SORT_STRING));
    }

    /**
     * Apply the siblings as an intact `allOf` branch of the target. Used when
     * a collision has no meaning-preserving merge: the target keeps the top
     * level that plain substitution used to give it — so nothing that reads a
     * schema's own keywords regresses — and the siblings stay whole, with
     * their interacting keywords still together.
     *
     * @param array<int|string, mixed> $target
     * @param array<int|string, mixed> $siblings
     *
     * @return array<int|string, mixed>
     */
    private static function applySiblingsAsBranch(array $target, array $siblings): array
    {
        // When flattening is impossible, an unevaluated sibling must
        // remain outside the branch so it can see the target's annotations.
        if (self::readsEvaluatedMembers($siblings)) {
            return self::applyAsBranch($target, $siblings);
        }

        if (self::hasMalformedAllOf($target)) {
            return ['allOf' => [$target, $siblings]];
        }

        $target['allOf'] = [...self::allOfBranches($target), $siblings];

        return $target;
    }

    /**
     * Apply the target as an intact `allOf` branch of the siblings, for the
     * cases a flat merge cannot serve. The siblings stay at the top level so
     * they retain their dialect and can see the target's evaluated members.
     *
     * @param array<int|string, mixed> $target
     * @param array<int|string, mixed> $siblings
     *
     * @return array<int|string, mixed>
     */
    private static function applyAsBranch(array $target, array $siblings): array
    {
        if (self::hasMalformedAllOf($siblings)) {
            return ['allOf' => [$target, $siblings]];
        }

        $siblings['allOf'] = [$target, ...self::allOfBranches($siblings)];

        return $siblings;
    }

    /**
     * `allOf` must be a non-empty array of schemas. Anything else is a spec
     * error and must survive the merge: concatenating branch lists would turn
     * an empty or non-schema one into a well-formed list and silence the
     * validator.
     *
     * @see https://json-schema.org/draft/2020-12/json-schema-core#name-allof
     *
     * @param array<int|string, mixed> $schema
     */
    private static function hasMalformedAllOf(array $schema): bool
    {
        if (!array_key_exists('allOf', $schema)) {
            return false;
        }

        $branches = $schema['allOf'];
        if (!is_array($branches) || !array_is_list($branches) || $branches === []) {
            return true;
        }

        foreach ($branches as $branch) {
            if (!self::isSchemaShaped($branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $schema
     *
     * @return list<mixed>
     */
    private static function allOfBranches(array $schema): array
    {
        $branches = $schema['allOf'] ?? [];

        // hasMalformedAllOf() has already rejected every other shape.
        return is_array($branches) && array_is_list($branches) ? $branches : [];
    }

    /**
     * @param array<int|string, mixed> $node
     * @param array<string, mixed> $root currently-walked document's root
     * @param list<string> $chain canonical pointer-refs already on the resolution stack — used to detect cycles
     * @param bool $insideUserNamedMap true when `$node` is the direct children
     *                                 dict of a user-named map (`properties`,
     *                                 `components.schemas`, `paths`, etc. —
     *                                 see {@see self::USER_NAMED_MAP_KEYS}).
     *                                 At this level the keys are arbitrary
     *                                 user-chosen names — not OAS keywords —
     *                                 so neither the `$ref`-at-top guard nor
     *                                 the opaque-key carve-out fire. The flag
     *                                 resets one level deeper, where each
     *                                 named entry is itself an OAS object.
     * @param array<string, array<string, mixed>|bool> $documentCache external document cache for this resolution
     * @param bool $isSchema true when `$node` is a Schema Object. Only there is
     *                       `$ref` a JSON Schema in-place applicator whose
     *                       siblings must survive resolution; everywhere else
     *                       `$ref` is an OAS Reference Object and siblings are
     *                       ignored. Tracked positionally so a malformed
     *                       Reference Object (`{$ref, required: true}` on a
     *                       Parameter, say) keeps resolving as before instead
     *                       of being rewritten into a schema-shaped `allOf`.
     * @param bool $entriesAreSchemas true when every direct child of `$node` is
     *                                a Schema Object — the `properties` map, the
     *                                `allOf` list, `components.schemas`, etc.
     * @param MediaPosition $mediaPosition the use site's position, inherited
     *                                     by a reference target without cloning
     *                                     the document context for each field
     */
    private static function walk(
        array &$node,
        array $root,
        array $chain,
        bool $insideUserNamedMap,
        RefResolutionContext $context,
        array &$documentCache,
        bool $captureImplicitSchemaName = false,
        bool $isSchema = false,
        bool $entriesAreSchemas = false,
        MediaPosition $mediaPosition = MediaPosition::Other,
    ): void {
        // Reserve both provenance fields for resolver-generated data. Keys at
        // the current level of a user-named map are property/component names,
        // not Schema Object fields, so preserve them and scrub the provenance
        // only after descending into each named child.
        if (!$insideUserNamedMap) {
            unset(
                $node[self::LEGACY_IMPLICIT_SCHEMA_NAME_EXTENSION],
                $node[self::IMPLICIT_SCHEMA_NAME_EXTENSION],
                $node[self::SCHEMA_ORIGIN_EXTENSION],
            );
        }

        // A Schema Object may declare its own `$schema`, making it the root of
        // a schema resource with a dialect of its own. Whether `$ref` siblings
        // apply is a property of that dialect, so re-decide it here and let the
        // answer flow to this subtree only.
        $ownDeclaration = [];
        if ($isSchema && !$insideUserNamedMap && array_key_exists('$schema', $node)) {
            $ownDeclaration = ['$schema' => $node['$schema']];
            $context = self::dialectContext($ownDeclaration, $context);
        }

        // An `$id` makes this schema a resource whose URI is the base for the
        // references inside it, its own `$ref` included.
        if ($isSchema && !$insideUserNamedMap && is_string($node['$id'] ?? null)) {
            $resourceUri = self::resourceUri($node, self::baseUri($context));
            if ($resourceUri !== null) {
                $context = $context->withBaseUri($resourceUri);
                // A copy substituted for a `$ref` is not the resource; the
                // definition stays where it was written. Left in place, every
                // copy would claim the same URI, and opis rejects a schema in
                // which two subschemas do (`DuplicateSchemaIdException`).
                if ($context->withinRefTarget) {
                    unset($node['$id']);
                }
            }
        }

        if (!$insideUserNamedMap && array_key_exists('$ref', $node)) {
            $ref = self::assertStringRef($node['$ref']);
            $siblings = $isSchema && $context->appliesRefSiblings() ? self::refSiblingsToApply($node, true) : null;
            // Siblings narrow how the alternative validates; they do not change
            // *which* component it names, so the implicit discriminator mapping
            // has to survive them — dropping it would shrink the lowered
            // known-value enum and reject legitimate payloads.
            $implicitSchemaName = $captureImplicitSchemaName
                ? self::implicitSchemaNameFromRef($ref)
                : null;
            self::resolveRef($node, $ref, $root, $chain, $context, $documentCache, $isSchema, $mediaPosition);
            if ($siblings !== null) {
                self::walk($siblings, $root, $chain, false, $context, $documentCache, isSchema: true);
                $node = self::mergeRefSiblings($node, $siblings, $context->schemaDialect());
                // The node now mixes the target with the siblings, so no
                // single declaration names it, nor what it inherits.
                $node[self::SCHEMA_ORIGIN_EXTENSION] = false;
            }
            if ($implicitSchemaName !== null) {
                $node[self::IMPLICIT_SCHEMA_NAME_EXTENSION] = $implicitSchemaName;
            }

            // `{$schema: <unreadable>, $ref: …}`: the declaration sits on the
            // very node substitution replaces, and it names no dialect the
            // siblings could have carried it through. Re-attach it so the
            // converter still reports the spec error.
            if ($ownDeclaration !== [] && $context->declaresUnreadableDialect()) {
                $node = self::underDeclaration($node, $ownDeclaration);
            }

            return;
        }

        $oasFields = !$isSchema && !$insideUserNamedMap && !$entriesAreSchemas;
        foreach ($node as $key => &$child) {
            if (!is_array($child)) {
                if (is_bool($child) && $mediaPosition->acceptsBoolean($key, $context->version)) {
                    $child = OpenApiSchemaConverter::booleanSchema($child);
                }
                continue;
            }

            // Inside a user-named map, keys are arbitrary names chosen by
            // the spec author — a property literally named `default` is a
            // property, not a JSON Schema default-value declaration. Skip
            // both the opaque-key carve-out and the `examples` dispatch
            // here; both only make sense when the key is being treated as
            // an OAS keyword.
            if (!$insideUserNamedMap) {
                // Opaque user data per OAS 3.x / JSON Schema (`default`,
                // `example`, `enum` items, `const`): the value is literal
                // sample data and a `$ref` key nested inside is a data
                // field, not a Reference Object. Resolving it would corrupt
                // the data, and — if remote refs are enabled — fetch
                // attacker-controlled URLs as a side effect. The invariant
                // is "opaque means opaque": no descent, no ref
                // interpretation, ever.
                if (in_array($key, self::ALWAYS_OPAQUE_KEYS, true)) {
                    continue;
                }

                // `examples` is shape-dependent. The two OAS uses disagree:
                //  - Schema Object 3.1: an array of opaque sample values.
                //  - Parameter / Header / MediaType / RequestBody / Response:
                //    a map keyed by example name, where each entry is an
                //    Example Object (or a Reference Object pointing at one).
                // Disambiguate by shape — the two valid containers are
                // required to be a list and a map respectively, so
                // `array_is_list` is a sufficient discriminator that keeps
                // the walker stateless.
                if ($key === 'examples') {
                    if (array_is_list($child)) {
                        // List form = Schema 3.1 array of opaque values; skip.
                        continue;
                    }

                    // Map form = Example Object entries; dispatch to the
                    // helper that preserves Reference Object semantics at
                    // the entry root while treating each entry's `value`
                    // field as opaque.
                    self::walkExamplesMap($child, $root, $chain, $context, $documentCache);

                    continue;
                }

                if (in_array($key, ['oneOf', 'anyOf'], true) && array_is_list($child)) {
                    foreach ($child as &$alternative) {
                        if (is_array($alternative)) {
                            self::walk($alternative, $root, $chain, false, $context, $documentCache, true, true, mediaPosition: $mediaPosition === MediaPosition::Extension ? $mediaPosition : MediaPosition::Other);
                        }
                    }
                    unset($alternative);

                    continue;
                }
            }

            // additionalProperties is intentionally excluded: its value is a single
            // schema (not a dict of schemas), so a direct $ref under it is a
            // legitimate Reference Object that must resolve.
            // The keys of a content map are names, even a key literally
            // named 'schema'. Its values are Media Type Objects. The same
            // reference can occur elsewhere as a non-media object.
            $position = $oasFields || $mediaPosition !== MediaPosition::Other
                ? $mediaPosition->child($key, $context->version, $oasFields)
                : MediaPosition::Other;
            $childInsideUserNamedMap = $position === MediaPosition::MediaMap ||
                (!$insideUserNamedMap && in_array($key, self::USER_NAMED_MAP_KEYS, true));
            if ($entriesAreSchemas) {
                // Most of a document; it needs no call.
                $childIsSchema = true;
                $childEntriesAreSchemas = false;
            } elseif ($isSchema && !$insideUserNamedMap) {
                [$childIsSchema, $childEntriesAreSchemas] = self::subschemaPosition($key, $child);
                if (!$childIsSchema && !$childEntriesAreSchemas && str_starts_with((string) $key, 'x-')) {
                    $position = MediaPosition::Extension;
                }
            } else {
                [$childIsSchema, $childEntriesAreSchemas] = self::childSchemaPosition($key, $child, $insideUserNamedMap, false, false);
            }
            self::walk(
                $child,
                $root,
                $chain,
                $childInsideUserNamedMap,
                $context,
                $documentCache,
                false,
                $childIsSchema,
                $childEntriesAreSchemas,
                $position,
            );
        }
        unset($child);
    }

    /**
     * Classify a child node's Schema Object position from its key and the
     * parent's position. Returns `[childIsSchema, childEntriesAreSchemas]`
     * matching the same-named {@see self::walk()} parameters.
     *
     * @param array<int|string, mixed> $child
     *
     * @return array{0: bool, 1: bool}
     */
    private static function childSchemaPosition(
        int|string $key,
        array $child,
        bool $insideUserNamedMap,
        bool $isSchema,
        bool $entriesAreSchemas,
    ): array {
        if ($entriesAreSchemas) {
            return [true, false];
        }

        if ($insideUserNamedMap) {
            // Entries of a non-schema user-named map (`paths`, `responses`,
            // `components.parameters`, …) are OAS objects, not schemas.
            return [false, false];
        }

        if ($isSchema) {
            return self::subschemaPosition($key, $child);
        }

        // Schema Objects reached from a non-schema OAS object: the `schema`
        // field of Parameter / Header / MediaType Objects, the OAS 3.2
        // MediaType `itemSchema`, and the entries of `components.schemas`.
        return [$key === 'schema' || $key === 'itemSchema', $key === 'schemas'];
    }

    private static function implicitSchemaNameFromRef(string $ref): ?string
    {
        $prefix = '#/components/schemas/';
        if (!str_starts_with($ref, $prefix)) {
            return null;
        }

        $segment = substr($ref, strlen($prefix));
        if ($segment === '' || str_contains($segment, '/')) {
            return null;
        }

        return self::decodePointerSegment($segment);
    }

    /**
     * Narrow a `$ref` value to a string or throw `NonStringRef`. Centralized
     * so the main walker and the examples-map helper produce identical
     * diagnostics — drift between the two sites would let a non-string
     * `$ref` in a Parameter/Header/MediaType `examples` entry surface a less
     * informative error than one in any other position.
     */
    private static function assertStringRef(mixed $ref): string
    {
        if (!is_string($ref)) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::NonStringRef,
                sprintf('Invalid $ref: expected string, got %s', get_debug_type($ref)),
            );
        }

        return $ref;
    }

    /**
     * Walk the map form of `examples` (Parameter / Header / MediaType /
     * RequestBody / Response). Each entry is either an Example Object or a
     * Reference Object pointing at one. Reference Objects resolve normally;
     * Example Objects' `value` field is opaque user data and is NOT walked.
     * Non-array entries (a malformed scalar in the map) are passed through
     * unchanged — consistent with how the main `walk()` treats non-array
     * children; spec-shape validation is not the resolver's responsibility.
     *
     * Kept as a dedicated helper because the inner shape — "$ref at entry
     * root MAY be a Reference Object, but `value` underneath an entry is
     * always opaque" — does not fit the flat key-list carve-out used by the
     * main walk().
     *
     * @param array<int|string, mixed> $map
     * @param array<string, mixed> $root
     * @param list<string> $chain
     * @param array<string, array<string, mixed>|bool> $documentCache
     */
    private static function walkExamplesMap(
        array &$map,
        array $root,
        array $chain,
        RefResolutionContext $context,
        array &$documentCache,
    ): void {
        foreach ($map as &$entry) {
            if (!is_array($entry)) {
                continue;
            }

            // Reference Object case: an examples-map entry MAY be `{$ref: ...}`
            // per OAS 3.x to share a definition from `components.examples`.
            if (array_key_exists('$ref', $entry)) {
                $ref = self::assertStringRef($entry['$ref']);
                self::resolveRef($entry, $ref, $root, $chain, $context, $documentCache);

                continue;
            }

            // Example Object: walk children EXCEPT `value` (opaque). The
            // `$insidePropertiesMap` argument is deliberately false here —
            // an Example Object's children are not a properties map, so a
            // child literally named `$ref` (unusual, but legal in a vendor
            // extension like `x-shared: { $ref: '#/...' }`) is a real
            // Reference Object that must resolve.
            foreach ($entry as $childKey => &$child) {
                if (!is_array($child)) {
                    continue;
                }
                if ($childKey === 'value') {
                    continue;
                }
                self::walk($child, $root, $chain, false, $context, $documentCache);
            }
            unset($child);
        }
        unset($entry);
    }

    /**
     * @param array<int|string, mixed> $node
     * @param array<string, mixed> $root
     * @param list<string> $chain
     * @param array<string, array<string, mixed>|bool> $documentCache
     * @param bool $targetIsSchema the referring node's Schema Object position,
     *                             which the target inherits — a `$ref` in a
     *                             schema always points at a schema
     */
    private static function resolveRef(
        array &$node,
        string $ref,
        array $root,
        array $chain,
        RefResolutionContext $context,
        array &$documentCache,
        bool $targetIsSchema = false,
        MediaPosition $mediaPosition = MediaPosition::Other,
    ): void {
        if ($ref === '') {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::EmptyRef,
                'Invalid $ref: empty string is not a reference',
                ref: $ref,
            );
        }

        if (str_starts_with($ref, 'file://')) {
            // Reject `file://` separately from ordinary path refs so a
            // visual scan of the spec doesn't gloss over it. Ordinary local
            // paths are canonicalized and checked against the configured
            // filesystem root by ExternalRefLoader.
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::FileSchemeNotSupported,
                sprintf(
                    '`file://` $ref is not supported: %s. '
                    . 'Use a relative or absolute filesystem path instead.',
                    $ref,
                ),
                ref: $ref,
            );
        }

        $resourcePointer = self::resourcePointer($ref, $root, $context);
        if ($resourcePointer !== null) {
            self::resolveFragmentIn(
                $node,
                $ref,
                $resourcePointer,
                $root,
                self::canonicalChainKey($context->sourceFile, $resourcePointer),
                sprintf('Unresolvable $ref: target not found for %s', $ref),
                $chain,
                $context,
                $context,
                $documentCache,
                $targetIsSchema,
                $mediaPosition,
            );

            return;
        }

        if ($ref === '#' && $targetIsSchema && $context->sourceFile !== null && !array_key_exists('openapi', $root)) {
            // A JSON Schema file that calls itself by its root, as the
            // reference that led here called it by its name.
            self::descendIntoLoadedDocument($node, $ref, '', $chain, $context->sourceFile, $root, $context->withSourceFile($context->sourceFile), $documentCache, true, $mediaPosition);

            return;
        }

        if ($ref === '#/' || $ref === '#') {
            // A bare root pointer substitutes the entire spec in place,
            // which triggers unbounded recursion before cycle detection
            // can help. Reject with a specific message so the author
            // doesn't chase a confusing "Circular" error.
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::RootPointerRef,
                'Invalid $ref: root pointer "' . $ref . '" is not a reference to a definition',
                ref: $ref,
            );
        }

        if (str_starts_with($ref, 'http://') || str_starts_with($ref, 'https://')) {
            // Redact the parameter in this frame so a fetch-failure stack trace
            // prints the safe URL, not the credential-bearing original.
            $rawRef = $ref;
            $ref = HttpRefLoader::redactSensitiveUrlData($ref); // @phpstan-ignore assign.unused (scrubs the argument slot)
            self::resolveHttpRef($node, $rawRef, $chain, $context, $documentCache, $targetIsSchema, $mediaPosition);

            return;
        }

        if (str_starts_with($ref, '#/')) {
            self::resolveInternalRef($node, $ref, $root, $chain, $context, $documentCache, $targetIsSchema, $mediaPosition);

            return;
        }

        if (str_starts_with($ref, '#')) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::BareFragmentRef,
                sprintf('Invalid $ref: bare fragment %s is not a JSON Pointer (expected "#/..." form)', $ref),
                ref: $ref,
            );
        }

        if ($context->sourceFile === null) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::LocalRefRequiresSourceFile,
                sprintf(
                    'External $ref %s cannot be resolved because the resolver was '
                    . 'invoked without a source file. Pass $sourceFile to OpenApiRefResolver::resolve() '
                    . '(OpenApiSpecLoader does this automatically).',
                    $ref,
                ),
                ref: $ref,
            );
        }

        // RFC 3986 base resolution: when the current document was loaded
        // over HTTP(S), a relative ref resolves against that URL — not
        // against any local filesystem path. Without this branch, dirname()
        // on the URL would produce nonsense like `dirname('https:')` and
        // the user would see a confusing LocalRefNotFound.
        if (str_starts_with($context->sourceFile, 'http://') || str_starts_with($context->sourceFile, 'https://')) {
            $resolvedUrl = self::resolveRelativeUrl($context->sourceFile, $ref);
            self::resolveHttpRef($node, $resolvedUrl, $chain, $context, $documentCache, $targetIsSchema, $mediaPosition);

            return;
        }

        self::resolveExternalRef($node, $ref, $chain, $context, $documentCache, $targetIsSchema, $mediaPosition);
    }

    private static function dirnameUrl(string $path): string
    {
        $lastSlash = strrpos($path, '/');
        if ($lastSlash === false || $lastSlash === 0) {
            return '';
        }

        return substr($path, 0, $lastSlash);
    }

    /**
     * @param array<int|string, mixed> $node
     * @param array<string, mixed> $root
     * @param list<string> $chain
     * @param array<string, array<string, mixed>|bool> $documentCache
     */
    private static function resolveInternalRef(
        array &$node,
        string $ref,
        array $root,
        array $chain,
        RefResolutionContext $context,
        array &$documentCache,
        bool $targetIsSchema,
        MediaPosition $mediaPosition,
    ): void {
        // Canonicalize internal refs against the current document so cycles
        // that span files are detected against per-file pointers, not the
        // raw `#/...` string (which is ambiguous across documents).
        self::resolveFragmentIn(
            $node,
            $ref,
            $ref,
            $root,
            self::canonicalChainKey($context->sourceFile, $ref),
            sprintf('Unresolvable $ref: target not found for %s', $ref),
            $chain,
            $context,
            $context,
            $documentCache,
            $targetIsSchema,
            $mediaPosition,
        );
    }

    /**
     * Resolve a `#/...` pointer inside `$root`: cycle detection, lookup, the
     * object-target guard, then recursion with the chain extended. Shared by
     * same-document refs and the fragment half of external refs, which differ
     * only in which document is the root and how the chain key is spelled.
     *
     * @param array<int|string, mixed> $node
     * @param array<string, mixed> $root
     * @param list<string> $chain
     * @param array<string, array<string, mixed>|bool> $documentCache
     */
    private static function resolveFragmentIn(
        array &$node,
        string $ref,
        string $internalRef,
        array $root,
        #[SensitiveParameter]
        string $chainKey,
        string $unresolvableMessage,
        array $chain,
        RefResolutionContext $lookupContext,
        RefResolutionContext $context,
        array &$documentCache,
        bool $targetIsSchema,
        MediaPosition $mediaPosition,
    ): void {
        if (!$targetIsSchema && $mediaPosition !== MediaPosition::Extension && in_array($chainKey, $chain, true)) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::CircularRef,
                sprintf('Circular $ref detected: %s', self::diagnosticRefChain([...$chain, $chainKey])),
                ref: $ref,
            );
        }

        [$found, $target] = self::lookup($internalRef, $root);
        if (!$found) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::UnresolvableRef,
                $unresolvableMessage,
                ref: $ref,
            );
        }

        if (!is_array($target)) {
            $target = self::normalizeEmptyObjectRefTarget($target);
        }
        if (is_bool($target) && $targetIsSchema && $mediaPosition->allowsBooleanTarget($context->version)) {
            $target = OpenApiSchemaConverter::booleanSchema($target);
        }
        if (!is_array($target)) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::NonObjectRefTarget,
                sprintf('$ref target is not an object: %s points to a %s value', $ref, get_debug_type($target)),
                ref: $ref,
            );
        }

        // Push canonicalized ref onto the chain before recursing so nested
        // self-references are detected as cycles; then replace the node with
        // the target. Sibling keys alongside $ref are dropped here per OAS 3.0
        // ("any sibling elements of a $ref are ignored"); for 3.1/3.2 Schema
        // Objects the caller re-applies them around this result.
        [$targetContext, $declaration] = self::enclosingResource($root, $internalRef, $lookupContext);
        // The target's references resolve against the base where it was
        // written, not the referring site's. Derived from the pointer alone,
        // so the memo key needs no part for it.
        $targetContext = $targetContext->forRefTarget(
            self::resourceIndex($root, $lookupContext)['bases'] === [] ? null : self::baseUriAt($root, $internalRef, $lookupContext),
        );
        $memoKey = self::walkMemoKey($chainKey, $targetIsSchema, $targetContext, $mediaPosition);
        if (self::$recursive === [] && isset(self::$walkMemo[$memoKey])) {
            $target = self::$walkMemo[$memoKey];
        } else {
            $target = self::walkTarget(
                $target,
                $root,
                $chain,
                $chainKey,
                $memoKey,
                $targetContext,
                $documentCache,
                $targetIsSchema,
                $mediaPosition,
                $lookupContext,
                $internalRef,
            );
        }
        $node = $declaration === [] ? $target : self::preserveResourceDialect($target, $declaration, $context, $targetIsSchema);
    }

    /**
     * @param array<int|string, mixed> $node
     * @param list<string> $chain
     * @param array<string, array<string, mixed>|bool> $documentCache
     */
    private static function resolveExternalRef(
        array &$node,
        string $ref,
        array $chain,
        RefResolutionContext $context,
        array &$documentCache,
        bool $targetIsSchema,
        MediaPosition $mediaPosition,
    ): void {
        [$pathPart, $fragment, $hadHash] = self::splitRef($ref);

        if ($pathPart === '') {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::EmptyRef,
                sprintf('Invalid $ref: %s has an empty path part', $ref),
                ref: $ref,
            );
        }

        // A trailing `#` with nothing after it (`./pet.yaml#`) is
        // ambiguous. Reject it explicitly so the author makes the
        // intent clear: drop the `#` for whole-file, or write `#/...`
        // for a JSON Pointer.
        if ($hadHash && $fragment === '') {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::BareFragmentRef,
                sprintf('Invalid $ref: %s has an empty fragment after `#`', $ref),
                ref: $ref,
            );
        }

        // sourceFile non-null asserted by the caller (resolveRef).
        /** @var string $sourceFile */
        $sourceFile = $context->sourceFile;
        $document = ExternalRefLoader::loadDocument(
            $pathPart,
            $sourceFile,
            $documentCache,
            $context->allowedLocalRefRoots,
            allowBooleanSchema: $targetIsSchema && $fragment === '' && $mediaPosition->allowsBooleanTarget($context->version),
        );

        self::descendIntoLoadedDocument(
            $node,
            $ref,
            $fragment,
            $chain,
            $document->canonicalIdentifier,
            $document->decoded,
            $context->withSourceFile($document->canonicalIdentifier),
            $documentCache,
            $targetIsSchema,
            $mediaPosition,
        );
    }

    /**
     * @param array<int|string, mixed> $node
     * @param list<string> $chain
     * @param array<string, array<string, mixed>|bool> $documentCache
     */
    private static function resolveHttpRef(
        array &$node,
        string $ref,
        array $chain,
        RefResolutionContext $context,
        array &$documentCache,
        bool $targetIsSchema,
        MediaPosition $mediaPosition,
    ): void {
        $rawRef = $ref;
        $ref = HttpRefLoader::redactSensitiveUrlData($ref);

        if (!$context->allowRemoteRefs) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::RemoteRefDisallowed,
                sprintf(
                    'HTTP(S) $ref is disallowed: %s. '
                    . 'Pass allowRemoteRefs: true to OpenApiSpecLoader::configure() to enable it.',
                    $ref,
                ),
                ref: $ref,
            );
        }

        if ($context->httpClient === null || $context->requestFactory === null) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::HttpClientNotConfigured,
                sprintf(
                    'HTTP $ref %s requires a PSR-18 ClientInterface and PSR-17 '
                    . 'RequestFactoryInterface. Pass them to OpenApiSpecLoader::configure().',
                    $ref,
                ),
                ref: $ref,
            );
        }

        [$urlPart, $fragment, $hadHash] = self::splitRef($rawRef);

        if ($urlPart === '') {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::EmptyRef,
                sprintf('Invalid $ref: %s has an empty URL part', $ref),
                ref: $ref,
            );
        }

        if ($hadHash && $fragment === '') {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::BareFragmentRef,
                sprintf('Invalid $ref: %s has an empty fragment after `#`', $ref),
                ref: $ref,
            );
        }

        try {
            $document = HttpRefLoader::loadDocument(
                $urlPart,
                $context->httpClient,
                $context->requestFactory,
                $documentCache,
                $context->allowedRemoteRefHosts,
                $context->maxRemoteRefBytes,
                $context->remoteAuthorization,
                allowBooleanSchema: $targetIsSchema && $fragment === '' && $mediaPosition->allowsBooleanTarget($context->version),
            );
        } catch (InvalidOpenApiSpecException $e) {
            // Re-wrap remote-fetch failures with the resolution chain so
            // a failure 4 hops deep into a $ref tree shows the path that
            // got us there, not just the leaf URL.
            if ($e->reason === InvalidOpenApiSpecReason::RemoteRefFetchFailed && $chain !== []) {
                throw new InvalidOpenApiSpecException(
                    $e->reason,
                    sprintf('%s (via $ref chain: %s)', $e->getMessage(), self::diagnosticRefChain($chain)),
                    ref: $e->ref,
                    previous: $e,
                );
            }

            throw $e;
        }

        self::descendIntoLoadedDocument(
            $node,
            $ref,
            $fragment,
            $chain,
            $document->canonicalIdentifier,
            $document->decoded,
            $context->withSourceFile($document->canonicalIdentifier),
            $documentCache,
            $targetIsSchema,
            $mediaPosition,
        );
    }

    /** @param list<string> $chain */
    private static function diagnosticRefChain(array $chain): string
    {
        $safeChain = [];
        foreach ($chain as $ref) {
            $safeChain[] = HttpRefLoader::redactSensitiveUrlData($ref);
        }

        return implode(' -> ', $safeChain);
    }

    /**
     * Shared post-load step for both filesystem and HTTP external refs.
     * Performs cycle detection, fragment lookup, type guard, and recursion
     * with the source-file context shifted to the loaded document.
     *
     * @param array<int|string, mixed> $node
     * @param list<string> $chain
     * @param array<string, mixed> $newRoot
     * @param array<string, array<string, mixed>|bool> $documentCache
     */
    private static function descendIntoLoadedDocument(
        array &$node,
        string $ref,
        string $fragment,
        array $chain,
        #[SensitiveParameter]
        string $absoluteUri,
        array $newRoot,
        RefResolutionContext $context,
        array &$documentCache,
        bool $targetIsSchema,
        MediaPosition $mediaPosition,
    ): void {
        // The loaded document is its own schema resource: whether `$ref`
        // siblings apply inside it is decided by *its* dialect, not the
        // entry document's. Walking a bare fragment never sees the root's
        // `$schema`, so read it here, before anything under it resolves.
        $documentDeclaration = self::documentDeclaration($newRoot);
        $documentContext = self::dialectContext($documentDeclaration, $context);

        if ($fragment !== '') {
            $internalRef = '#' . $fragment;
            self::resolveFragmentIn(
                $node,
                $ref,
                $internalRef,
                $newRoot,
                self::canonicalChainKey($absoluteUri, $internalRef),
                sprintf('Unresolvable $ref: fragment %s not found in %s', $fragment, HttpRefLoader::redactSensitiveUrlData($absoluteUri)),
                $chain,
                $documentContext,
                $context,
                $documentCache,
                $targetIsSchema,
                $mediaPosition,
            );

            return;
        }

        // Whole-file/URL ref: chain key is the canonical absolute identifier;
        // the document root replaces the node, and walking continues against
        // that root.
        $chainKey = $absoluteUri;
        if (!$targetIsSchema && $mediaPosition !== MediaPosition::Extension && in_array($chainKey, $chain, true)) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::CircularRef,
                sprintf('Circular $ref detected: %s', self::diagnosticRefChain([...$chain, $chainKey])),
                ref: $ref,
            );
        }

        // The leading NUL keeps a document apart from any pointer into one:
        // those keys start with the chain key, which never contains a NUL.
        $memoKey = self::walkMemoKey("\0" . $chainKey, $targetIsSchema, $documentContext, $mediaPosition);
        if (self::$recursive === [] && isset(self::$walkMemo[$memoKey])) {
            $target = self::$walkMemo[$memoKey];
        } else {
            $target = self::walkTarget(
                $newRoot,
                $newRoot,
                $chain,
                $chainKey,
                $memoKey,
                $documentContext->forRefTarget(null),
                $documentCache,
                $targetIsSchema,
                $mediaPosition,
                $context,
                '',
            );
        }
        $node = $documentDeclaration === [] ? $target : self::preserveResourceDialect($target, $documentDeclaration, $context, $targetIsSchema);
    }

    /**
     * Walk a `$ref` target once and share the result between its sites. A
     * schema target that is already being walked is left as a reference to a
     * {@see RecursiveSchema}, filled in when that walk ends.
     *
     * @param array<array-key, mixed> $target
     * @param array<string, mixed> $root
     * @param list<string> $chain
     * @param array<string, array<string, mixed>|bool> $documentCache
     * @param string $internalRef the `#/...` pointer in the document of `$originContext`, or `''` for all of it
     *
     * @return array<array-key, mixed>
     */
    private static function walkTarget(
        array $target,
        array $root,
        array $chain,
        #[SensitiveParameter]
        string $chainKey,
        #[SensitiveParameter]
        string $memoKey,
        RefResolutionContext $context,
        array &$documentCache,
        bool $targetIsSchema,
        MediaPosition $mediaPosition,
        RefResolutionContext $originContext,
        string $internalRef,
    ): array {
        if (isset(self::$walkMemo[$memoKey])) {
            if (isset(self::$open[$memoKey])) {
                self::$reached = min(self::$reached, self::$open[$memoKey]);
            }

            return self::atSite(self::$walkMemo[$memoKey], $memoKey);
        }
        if (isset(self::$walking[$memoKey])) {
            self::$reached = min(self::$reached, self::$walking[$memoKey]);

            return self::recursiveReference(self::recursive($memoKey, $originContext, $internalRef, $mediaPosition));
        }

        $tracked = $targetIsSchema || $mediaPosition === MediaPosition::Extension;
        $depth = count($chain);
        $outerReached = self::$reached;
        self::$reached = PHP_INT_MAX;
        if ($tracked) {
            self::$walking[$memoKey] = $depth;
        }
        self::walk(
            $target,
            $root,
            [...$chain, $chainKey],
            false,
            $context,
            $documentCache,
            isSchema: $targetIsSchema,
            mediaPosition: $mediaPosition,
        );
        unset(self::$walking[$memoKey]);
        // Before the memo, so every site shares the marked target. `??=`
        // keeps the end of an alias chain. `{}` stays `[]`: callers test
        // for the empty schema by identity.
        if ($targetIsSchema && $target !== [] && !array_is_list($target)) {
            $target[self::SCHEMA_ORIGIN_EXTENSION] ??= self::originMarker(self::originFile($originContext), self::originPointer($internalRef));
        }
        self::$walkMemo[$memoKey] = $target;
        $reached = self::$reached;
        if ($reached <= $depth) {
            // It leads back to itself, or to a target that led here.
            self::closeCycle($depth);
            if ($tracked) {
                self::recursive($memoKey, $originContext, $internalRef, $mediaPosition)->resolveTo($target);
                if ($reached < $depth) {
                    self::$open[$memoKey] = $reached;
                }
            }
        }
        self::$reached = $reached < $depth ? min($outerReached, $reached) : $outerReached;

        return self::$recursive === [] ? $target : self::atSite($target, $memoKey);
    }

    /**
     * A walked target as its `$ref` site holds it. Only a site outside every
     * target gets a copy of a recursive one: copying each schema of a cycle
     * into the others grows exponentially with their number.
     *
     * @param array<array-key, mixed> $target
     *
     * @return array<array-key, mixed>
     */
    private static function atSite(array $target, #[SensitiveParameter] string $memoKey): array
    {
        if (self::$walking !== []) {
            return isset(self::$recursive[$memoKey]) ? self::recursiveReference(self::$recursive[$memoKey]) : $target;
        }
        // Outside every target a schema is never a bare reference: an alias of
        // a recursive schema is that schema, as an alias of any other is.
        $seen = [];
        while (($handle = $target[RecursiveSchema::KEY] ?? null) instanceof RecursiveSchema && !isset($seen[$handle->ref])) {
            $seen[$handle->ref] = true;
            $siblings = $target;
            unset($siblings['$ref'], $siblings[RecursiveSchema::KEY], $siblings[self::SCHEMA_ORIGIN_EXTENSION], $siblings[self::IMPLICIT_SCHEMA_NAME_EXTENSION]);
            $target = $siblings === [] ? $handle->schema() : self::mergeRefSiblings($handle->schema(), $siblings, null);
        }

        return $target;
    }

    /**
     * After the target at `$depth` is walked: a target that led to it now
     * leads as far as it does, and to none being walked if it leads nowhere
     * further up.
     */
    private static function closeCycle(int $depth): void
    {
        foreach (self::$open as $key => $reached) {
            if ($reached < $depth) {
                continue;
            }
            if (self::$reached < $depth) {
                self::$open[$key] = self::$reached;
            } else {
                unset(self::$open[$key]);
            }
        }
    }

    private static function recursive(#[SensitiveParameter] string $memoKey, RefResolutionContext $context, string $internalRef, MediaPosition $mediaPosition): RecursiveSchema
    {
        return self::$recursive[$memoKey] ??= new RecursiveSchema(
            $mediaPosition === MediaPosition::Extension ? '' : self::recursiveName($context, $internalRef),
            self::originFile($context) . '#' . self::originPointer($internalRef),
        );
    }

    /** @return array<string, mixed> */
    private static function recursiveReference(RecursiveSchema $schema): array
    {
        // Unnamed below an `x-` field, where nothing follows it.
        return ['$ref' => $schema->ref, RecursiveSchema::KEY => $schema->name === '' ? null : $schema];
    }

    /** The last segment of the target's location, made unique in the document. A failure shows it: no query of a URL. */
    private static function recursiveName(RefResolutionContext $context, string $internalRef): string
    {
        $base = RecursiveSchema::definitionName($internalRef === '' ? '/' . explode('?', (string) self::originFile($context))[0] : $internalRef);
        for ($name = $base, $i = 2; isset(self::$recursiveNames[$name]); $i++) {
            $name = $base . '_' . $i;
        }
        self::$recursiveNames[$name] = true;

        return $name;
    }

    /**
     * Reject a schema that applies itself to the same value (`A: {allOf: [A]}`,
     * `A: {$ref: B}` with `B: {$ref: A}`): no value can ever be judged by it.
     * One depth-first search over the keywords that stay on the value, so each
     * schema is read once.
     *
     * @param array<string, bool> $checked by name: false while on the path, true once cleared
     * @param list<string> $path
     */
    private static function assertReachesAnotherValue(RecursiveSchema $schema, array &$checked, array $path): void
    {
        $checked[$schema->name] = false;
        $path[] = $schema->ref;
        $nodes = [$schema->schema()];
        while ($nodes !== []) {
            $node = array_pop($nodes);
            $next = $node[RecursiveSchema::KEY] ?? null;
            if ($next instanceof RecursiveSchema) {
                $done = $checked[$next->name] ?? null;
                if ($done === false) {
                    throw new InvalidOpenApiSpecException(
                        InvalidOpenApiSpecReason::CircularRef,
                        sprintf(
                            'Circular $ref detected: %s. Each schema applies the next one to the same value, so no value can be checked. A recursive schema must reach itself through a property, an array item or another nested value.',
                            implode(' -> ', [...array_slice($path, (int) array_search($next->ref, $path, true)), $next->ref]),
                        ),
                        ref: $next->ref,
                    );
                }
                if ($done === null) {
                    self::assertReachesAnotherValue($next, $checked, $path);
                }
            }
            foreach ($node as $key => $child) {
                if (!is_array($child)) {
                    continue;
                }
                $children = match ($key) {
                    'allOf', 'anyOf', 'oneOf', 'dependentSchemas', 'dependencies' => $child,
                    'not', 'if', 'then', 'else' => [$child],
                    default => [],
                };
                foreach ($children as $branch) {
                    if (is_array($branch)) {
                        $nodes[] = $branch;
                    }
                }
            }
        }
        $checked[$schema->name] = true;
    }

    /**
     * The {@see self::$walkMemo} key of a target: what names it, plus the
     * parts of the walk that can differ between two sites reaching it. Every
     * other context field is fixed for the whole resolution.
     */
    private static function walkMemoKey(
        #[SensitiveParameter]
        string $target,
        bool $targetIsSchema,
        RefResolutionContext $context,
        MediaPosition $mediaPosition,
    ): string {
        return $target
            . "\0" . ($targetIsSchema ? '1' : '0')
            . "\0" . $mediaPosition->name
            . "\0" . ($context->schemaDeclaration === [] ? '' : serialize($context->schemaDeclaration))
            . "\0" . ($context->sourceFile ?? '');
    }

    /**
     * The pointer a `$ref` names when it addresses an embedded schema
     * resource of the current document by URI, or `null` when it does not and
     * the ordinary rules apply. JSON Schema resolves `$ref` against the base
     * URI an enclosing `$id` sets, and a resource embedded in the document is
     * found there rather than fetched.
     *
     * A same-document pointer (`#/components/schemas/…`) written inside a
     * schema with an `$id` strictly names a location in that resource. When
     * the resource has no such location it keeps resolving from the document
     * root, which is how it read before `$id` was honoured.
     *
     * @see https://json-schema.org/draft/2020-12/json-schema-core#name-the-id-keyword
     * @see https://spec.openapis.org/oas/v3.1.1.html#relative-references-in-api-description-uris
     *
     * @param array<string, mixed> $root
     */
    private static function resourcePointer(string $ref, array $root, RefResolutionContext $context): ?string
    {
        $ids = self::resourceIndex($root, $context)['ids'];
        if ($ids === []) {
            return null;
        }

        $uri = Uri::merge($ref, self::baseUri($context));
        if ($uri === null) {
            return null;
        }

        [$resource] = explode('#', (string) $uri, 2);
        $fragment = $uri->fragment() ?? '';
        // A plain-name fragment is an `$anchor`, which this resolver does not index.
        if (!isset($ids[$resource]) || ($fragment !== '' && $fragment[0] !== '/')) {
            return null;
        }

        $pointer = '#' . $ids[$resource] . $fragment;
        if ($pointer === '#' || (str_starts_with($ref, '#') && !self::lookup($pointer, $root)[0])) {
            return null;
        }

        return $pointer;
    }

    /**
     * The `$id` base URI in force at a pointer: that of the innermost resource
     * enclosing it, the pointer itself excluded — walking the target applies
     * the target's own `$id`.
     *
     * @param array<string, mixed> $root
     */
    private static function baseUriAt(array $root, string $internalRef, RefResolutionContext $context): ?string
    {
        $bases = self::resourceIndex($root, $context)['bases'];
        if ($bases === []) {
            return null;
        }

        $segments = array_map(
            static fn(string $segment): string => self::escapePointerSegment(self::decodePointerSegment($segment)),
            explode('/', substr($internalRef, 1)),
        );

        // Innermost first; the pointer's own segment is not an ancestor.
        array_pop($segments);
        while ($segments !== []) {
            $ancestor = implode('/', $segments);
            if (isset($bases[$ancestor])) {
                return $bases[$ancestor];
            }

            array_pop($segments);
        }

        return null;
    }

    /**
     * Index the document's schema resources once per resolution, before any
     * reference is followed: a `$ref` may name a resource written after it.
     *
     * @param array<string, mixed> $root
     *
     * @return array{ids: array<string, string>, bases: array<string, string>}
     */
    private static function resourceIndex(array $root, RefResolutionContext $context): array
    {
        $key = $context->sourceFile ?? '';
        if (!isset(self::$resourceIndexes[$key])) {
            $index = ['ids' => [], 'bases' => []];
            // Most documents have no `$id` at all; a text search finds that
            // several times faster than the structural pass.
            $json = json_encode($root, JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($json === false || str_contains($json, '"$id":')) {
                // An OpenAPI document's root is not a schema; a referenced JSON Schema file's is.
                $rootIsSchema = !array_key_exists('openapi', $root);
                self::indexResources($root, '', self::documentBaseUri($context->sourceFile), false, $rootIsSchema, false, $index);
            }
            self::$resourceIndexes[$key] = $index;
        }

        return self::$resourceIndexes[$key];
    }

    /**
     * Collect `$id`s in Schema Object positions, classified the way
     * {@see self::walk()} classifies them, so a `$ref` resolves to a resource
     * exactly when walking it would have entered one. The first resource to
     * claim a URI keeps it.
     *
     * @param array<int|string, mixed> $node
     * @param array{ids: array<string, string>, bases: array<string, string>} $index
     */
    private static function indexResources(
        array $node,
        string $pointer,
        ?string $base,
        bool $insideUserNamedMap,
        bool $isSchema,
        bool $entriesAreSchemas,
        array &$index,
    ): void {
        if ($isSchema && !$insideUserNamedMap) {
            $resourceUri = self::resourceUri($node, $base);
            if ($resourceUri !== null) {
                $index['ids'][$resourceUri] ??= $pointer;
                $index['bases'][$pointer] = $resourceUri;
                $base = $resourceUri;
            }
        }

        foreach ($node as $key => $child) {
            if (!is_array($child)) {
                continue;
            }

            if (!$insideUserNamedMap && ($key === 'examples' || in_array($key, self::ALWAYS_OPAQUE_KEYS, true))) {
                continue;
            }

            [$childIsSchema, $childEntriesAreSchemas] = self::childSchemaPosition(
                $key,
                $child,
                $insideUserNamedMap,
                $isSchema,
                $entriesAreSchemas,
            );
            // walk() reads `oneOf` / `anyOf` entries as schemas wherever they appear.
            $alternatives = !$insideUserNamedMap && in_array($key, ['oneOf', 'anyOf'], true);
            self::indexResources(
                $child,
                $pointer . '/' . self::escapePointerSegment((string) $key),
                $base,
                !$insideUserNamedMap && in_array($key, self::USER_NAMED_MAP_KEYS, true),
                $childIsSchema,
                $childEntriesAreSchemas || $alternatives,
                $index,
            );
        }
    }

    /**
     * The URI, without fragment, of the schema resource a node's `$id` starts,
     * or `null` when it starts none. A fragment-only `$id` (Draft 07's
     * `"#foo"`) names an anchor, not a resource.
     *
     * @param array<int|string, mixed> $node
     */
    private static function resourceUri(array $node, ?string $base): ?string
    {
        $id = $node['$id'] ?? null;
        if (!is_string($id) || $id === '' || $id[0] === '#') {
            return null;
        }

        $uri = Uri::merge($id, $base);
        if ($uri === null || ($uri->fragment() ?? '') !== '') {
            return null;
        }

        return explode('#', (string) $uri, 2)[0];
    }

    private static function baseUri(RefResolutionContext $context): ?string
    {
        return $context->baseUri ?? self::documentBaseUri($context->sourceFile);
    }

    /**
     * The document's retrieval URI, which a relative `$id` resolves against.
     * Only compared with other URIs built the same way, never fetched.
     */
    private static function documentBaseUri(?string $sourceFile): ?string
    {
        if ($sourceFile === null || str_starts_with($sourceFile, 'http://') || str_starts_with($sourceFile, 'https://')) {
            return $sourceFile;
        }

        $segments = array_map(rawurlencode(...), explode('/', str_replace('\\', '/', $sourceFile)));

        return 'file://' . ($segments[0] === '' ? '' : '/') . implode('/', $segments);
    }

    private static function normalizeEmptyObjectRefTarget(mixed $target): mixed
    {
        if ($target instanceof stdClass && get_object_vars($target) === []) {
            return [];
        }

        return $target;
    }

    /**
     * Split a `$ref` like `./schemas/pet.yaml#/components/schemas/Pet`
     * into path part, fragment (without the leading `#`), and a flag
     * marking whether `#` was present at all. Callers need the flag to
     * distinguish `./pet.yaml` (no `#`, whole-file) from `./pet.yaml#`
     * (empty fragment, ambiguous and rejected).
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private static function splitRef(string $ref): array
    {
        $parts = explode('#', $ref, 2);

        return isset($parts[1]) ? [$parts[0], $parts[1], true] : [$ref, '', false];
    }

    private static function canonicalChainKey(?string $sourceFile, string $ref): string
    {
        return ($sourceFile ?? '') . $ref;
    }

    /**
     * Returns `[found, value]` where `found` disambiguates a missing segment
     * from a literal `null` leaf — both of which could otherwise be the same
     * `null` return and silently misroute the error message.
     *
     * @param array<string, mixed> $root
     *
     * @return array{0: bool, 1: mixed}
     */
    private static function lookup(string $ref, array $root): array
    {
        $pointer = substr($ref, 2);
        if ($pointer === '') {
            return [true, $root];
        }

        return JsonPointer::walk(array_map(self::decodePointerSegment(...), explode('/', $pointer)), $root);
    }

    /**
     * `rawurldecode` runs first so percent-encoded segments produced by
     * URL-aware tooling also resolve.
     */
    private static function decodePointerSegment(string $segment): string
    {
        return strpbrk($segment, '%~') === false ? $segment : self::unescapePointerSegment(rawurldecode($segment));
    }
}
