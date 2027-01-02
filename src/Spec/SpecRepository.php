<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use stdClass;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Exception\SpecFileNotFoundException;
use Studio\Gesso\Internal\AdvisoryWarning;
use Studio\Gesso\Internal\HttpRefLoader;
use Studio\Gesso\Internal\OpenApiDocumentShapeNormalizer;
use Studio\Gesso\Internal\RemoteAuthorization;
use Studio\Gesso\Internal\SpecDocumentDecoder;
use Studio\Gesso\Internal\SpecPath;
use Studio\Gesso\OpenApiVersion;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_values;
use function file_exists;
use function file_get_contents;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function getenv;
use function implode;
use function is_array;
use function is_string;
use function realpath;
use function sprintf;
use function trim;

/**
 * One loader configuration and everything loaded under it.
 *
 * Holds nothing unserializable: PHPUnit's static backup copies the object
 * whole, and one unserializable member would drop all of it from the snapshot.
 * So the HTTP client and request factory stay on {@see OpenApiSpecLoader},
 * which passes them to every call that may load.
 *
 * @internal Implementation of the {@see OpenApiSpecLoader} facade.
 */
final class SpecRepository
{
    /**
     * Extensions are searched in the order listed; the first hit wins.
     * JSON is first for back-compat with the pre-existing bundle workflow.
     *
     * @var list<string>
     */
    private const SEARCH_EXTENSIONS = ['json', 'yaml', 'yml'];

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    /** @var array<string, array<string, stdClass>> */
    private array $objectEnums = [];

    /** @var array<string, array<string, list<string>>> spec name => its server base paths */
    private array $serverBasePaths = [];

    /** @var array<string, OpenApiPathItems> spec name => its webhook and callback Path Items */
    private array $pathItems = [];

    /** @var array<string, OpenApiPathMatcher> spec name => its matcher under the current strip prefixes */
    private array $pathMatchers = [];

    /**
     * Values are taken as given; {@see OpenApiSpecLoader::configure()}
     * validates and normalizes them.
     *
     * @param string[] $stripPrefixes
     * @param list<string> $allowedRemoteRefHosts
     * @param array<string, RemoteSpecSource> $remoteSpecs
     */
    public function __construct(
        public readonly ?string $basePath = null,
        private array $stripPrefixes = [],
        public readonly bool $allowRemoteRefs = false,
        public readonly array $allowedRemoteRefHosts = [],
        public readonly int $maxRemoteRefBytes = OpenApiSpecLoader::DEFAULT_MAX_REMOTE_REF_BYTES,
        public readonly array $remoteSpecs = [],
    ) {}

    /** @return array<string, mixed> */
    public function load(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): array
    {
        $spec = $this->loadConfined($specName, $client, $requestFactory);
        $broken = UnresolvedRef::in($spec)[0] ?? null;
        if ($broken !== null) {
            throw $broken->exception($specName);
        }

        return $spec;
    }

    /** @return array<string, mixed> */
    public function loadConfined(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): array
    {
        return $this->cache[$specName] ??= $this->readWithSource($specName, $client, $requestFactory)['spec'];
    }

    /**
     * Read once, keeping the source for the caller only. Normal loads cache
     * just the resolved spec. Doctor also needs to see where each $ref was.
     *
     * @return array{spec: array<string, mixed>, source: array<string, mixed>}
     */
    public function readWithSource(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): array
    {
        // A load makes many arrays and no cycles, so the garbage collector
        // would walk them again and again and free nothing.
        $collects = gc_enabled();
        gc_disable();

        try {
            return $this->read($specName, $client, $requestFactory);
        } finally {
            if ($collects) {
                gc_enable();
            }
        }
    }

    /** @return array<string, list<string>> */
    public function serverBasePaths(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): array
    {
        return $this->serverBasePaths[$specName] ??= OpenApiServerBasePaths::fromSpec($this->loadConfined($specName, $client, $requestFactory));
    }

    public function pathMatcher(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): OpenApiPathMatcher
    {
        if (isset($this->pathMatchers[$specName])) {
            return $this->pathMatchers[$specName];
        }

        $paths = $this->loadConfined($specName, $client, $requestFactory)['paths'] ?? [];
        // PHP turns a numeric key into an int. Such a path lacks its leading slash and can match nothing.
        $specPaths = array_values(array_filter(array_keys(is_array($paths) ? $paths : []), is_string(...)));

        return $this->pathMatchers[$specName] = OpenApiPathMatcher::shared($specPaths, $this->stripPrefixes, $this->serverBasePaths($specName, $client, $requestFactory));
    }

    public function pathItems(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): OpenApiPathItems
    {
        return $this->pathItems[$specName] ??= OpenApiPathItems::of($this->loadConfined($specName, $client, $requestFactory));
    }

    /** @return array<string, stdClass> */
    public function objectShapedComponentEnums(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): array
    {
        $this->loadConfined($specName, $client, $requestFactory);

        return $this->objectEnums[$specName] ?? [];
    }

    public function requireBasePath(): string
    {
        if ($this->basePath === null) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::BasePathNotConfigured,
                'OpenApiSpecLoader base path not configured. Set `spec.base_path` in gesso.php and register the PHPUnit '
                . 'extension that reads the file, <bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/> '
                . 'inside <extensions> in phpunit.xml. Or call OpenApiSpecLoader::configure() yourself.',
            );
        }

        return $this->basePath;
    }

    /** @return string[] */
    public function stripPrefixes(): array
    {
        return $this->stripPrefixes;
    }

    /**
     * Keeps the loaded specs: prefixes only affect request path matching.
     *
     * @param string[] $stripPrefixes
     */
    public function setStripPrefixes(array $stripPrefixes): void
    {
        $this->stripPrefixes = $stripPrefixes;
        $this->pathMatchers = [];
    }

    /** The process-wide pools are cleared by {@see OpenApiSpecLoader::clearCache()}. */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->objectEnums = [];
        $this->serverBasePaths = [];
        $this->pathItems = [];
        $this->pathMatchers = [];
    }

    /**
     * Reject an absent, malformed, or unsupported `openapi` value before
     * resolving refs or running any endpoint assertions — version selection
     * changes schema semantics. This also makes PHPUnit extension bootstrap
     * fail while eagerly loading its configured specs. Shared by the
     * filesystem and remote entry-document paths so both stay consistent.
     *
     * @param array<string, mixed> $decoded
     */
    private static function assertSupportedDocument(array $decoded, string $specName): void
    {
        try {
            $version = OpenApiVersion::fromSpec($decoded);
            OpenApiSchemaDialect::fromSpec($decoded, $version);
        } catch (InvalidOpenApiSpecException $e) {
            throw $e->withSpecName($specName);
        }

        if ($version === OpenApiVersion::V3_2 && array_key_exists('$self', $decoded)) {
            AdvisoryWarning::raise(
                sprintf(
                    "[OpenAPI 3.2 \$self] spec '%s' declares a \$self base URI, but this loader still resolves "
                    . 'relative references from the retrieved file path. Remove $self or pre-bundle the document '
                    . 'until $self-aware resolution is implemented.',
                    $specName,
                ),
            );
        }
    }

    private static function readEnvValue(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
        if ($value === false || !is_string($value)) {
            return null;
        }

        return $value;
    }

    private static function specFileNotFound(string $specName, string $basePath): SpecFileNotFoundException
    {
        return new SpecFileNotFoundException(
            $specName,
            $basePath,
            sprintf(
                'OpenAPI bundled spec not found: %s/%s (tried extensions: %s). '
                . 'Check spec.base_path and the spec name; Gesso reads the document at that path and does not build it.',
                $basePath,
                $specName,
                '.' . implode(', .', self::SEARCH_EXTENSIONS),
            ),
        );
    }

    /** @return array{spec: array<string, mixed>, source: array<string, mixed>} */
    private function read(string $specName, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): array
    {
        if (isset($this->remoteSpecs[$specName])) {
            return $this->loadRemoteSpec($specName, $this->remoteSpecs[$specName], $client, $requestFactory);
        }

        ['path' => $path, 'extension' => $extension] = $this->resolveSpecFile($specName);

        $content = file_get_contents($path);
        if ($content === false) {
            // I/O failure after resolveSpecFile() already confirmed the file
            // exists is practically always a permissions / concurrent-unlink
            // issue — treat the file as effectively missing.
            throw new SpecFileNotFoundException(
                $specName,
                $this->requireBasePath(),
                "Failed to read OpenAPI spec: {$path}",
            );
        }

        try {
            $decoded = match ($extension) {
                'json' => SpecDocumentDecoder::decodeJson($content, $path),
                'yaml', 'yml' => SpecDocumentDecoder::decodeYaml($content, $path, cache: true),
                default => throw new InvalidOpenApiSpecException(
                    InvalidOpenApiSpecReason::UnsupportedExtension,
                    "Unsupported spec extension: .{$extension}",
                ),
            };
        } catch (InvalidOpenApiSpecException $e) {
            throw $e->withSpecName($specName);
        }
        unset($content); // The memory peak comes later, while both trees exist.

        self::assertSupportedDocument($decoded, $specName);

        // Canonicalize the source path so the resolver's cycle detection
        // sees the same key for this file whether it's reached as the
        // entry spec or as the target of a relative ref from another
        // file. Without this, `basePath` containing `./` or symlinks
        // would yield two distinct chain keys for the same document.
        $canonicalPath = realpath($path);
        if ($canonicalPath === false) {
            // resolveSpecFile() proved the file existed; if realpath
            // fails now it's a races/permissions edge case. Fall back
            // to the raw path so the message still locates it for the
            // operator.
            $canonicalPath = $path;
        }

        try {
            $resolved = OpenApiRefResolver::resolve(
                $decoded,
                $canonicalPath,
                $client,
                $requestFactory,
                $this->allowRemoteRefs,
                $this->allowedRemoteRefHosts,
                $this->maxRemoteRefBytes,
                [$this->requireBasePath()],
                confine: true,
            );

            return ['spec' => $this->normalize($specName, $resolved), 'source' => $decoded];
        } catch (InvalidOpenApiSpecException $e) {
            // The resolver is stateless and therefore cannot know which spec
            // produced the throw. Re-wrap once so consumers (e.g. the coverage
            // extension) can surface the spec name in diagnostics without
            // having to correlate against the call site.
            throw $e->withSpecName($specName);
        }
    }

    /**
     * @param array<string, mixed> $resolved
     *
     * @return array<string, mixed>
     */
    private function normalize(string $specName, array $resolved): array
    {
        $schemas = is_array($resolved['components'] ?? null) ? $resolved['components']['schemas'] ?? null : null;
        $objectEnums = [];
        foreach (is_array($schemas) ? $schemas : [] as $name => $schema) {
            if (is_array($schema) && ($schema['enum'] ?? null) instanceof stdClass) {
                $objectEnums[(string) $name] = $schema['enum'];
            }
        }
        $this->objectEnums[$specName] = $objectEnums;

        return OpenApiDocumentShapeNormalizer::normalizeResolvedDocument($resolved);
    }

    /**
     * Load a spec whose entry document lives at an HTTP(S) URL (issue #407).
     *
     * The fetch goes through the same {@see HttpRefLoader} boundary as HTTP
     * `$ref` targets: host allowlist, no redirects, response-size limit, and
     * URL redaction all apply. Ref resolution then runs with the canonical
     * URL as the base, so relative `$ref`s inside the document resolve
     * against it per RFC 3986.
     *
     * @return array{spec: array<string, mixed>, source: array<string, mixed>}
     */
    private function loadRemoteSpec(string $specName, RemoteSpecSource $source, ?ClientInterface $client, ?RequestFactoryInterface $requestFactory): array
    {
        if ($client === null || $requestFactory === null) {
            // configure() guarantees the pairing; this guard keeps the
            // invariant explicit for static analysis and direct state abuse.
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::HttpClientNotConfigured,
                sprintf(
                    'Remote spec `%s` requires a PSR-18 ClientInterface and PSR-17 '
                    . 'RequestFactoryInterface. Pass them to OpenApiSpecLoader::configure().',
                    $specName,
                ),
                specName: $specName,
            );
        }

        $authorization = null;
        if ($source->authorizationEnv !== null) {
            $headerValue = self::readEnvValue($source->authorizationEnv);
            if ($headerValue === null || trim($headerValue) === '') {
                throw new InvalidOpenApiSpecException(
                    InvalidOpenApiSpecReason::RemoteSpecAuthEnvMissing,
                    sprintf(
                        'Remote spec `%s` sources its Authorization header from the environment '
                        . 'variable %s, which is not set (or empty). Export it before running '
                        . 'tests; its value is sent verbatim as the Authorization header.',
                        $specName,
                        $source->authorizationEnv,
                    ),
                    specName: $specName,
                );
            }

            $authorization = RemoteAuthorization::forUrl(trim($headerValue), $source->url);
        }

        $documentCache = [];

        try {
            $document = HttpRefLoader::loadDocument(
                $source->url,
                $client,
                $requestFactory,
                $documentCache,
                $this->allowedRemoteRefHosts,
                $this->maxRemoteRefBytes,
                $authorization,
                $source->expectedSha256,
            );
        } catch (InvalidOpenApiSpecException $e) {
            throw $e->withSpecName($specName);
        }

        self::assertSupportedDocument($document->decoded, $specName);

        try {
            $spec = $this->normalize(
                $specName,
                OpenApiRefResolver::resolve(
                    $document->decoded,
                    $document->canonicalIdentifier,
                    $client,
                    $requestFactory,
                    true,
                    $this->allowedRemoteRefHosts,
                    $this->maxRemoteRefBytes,
                    [$this->requireBasePath()],
                    $authorization,
                    // Seed the resolver with the pin-verified entry bytes so a
                    // $ref back to the entry URL reuses them instead of
                    // refetching — a second response would bypass the
                    // expectedSha256 check.
                    $documentCache,
                    confine: true,
                ),
            );

            return ['spec' => $spec, 'source' => $document->decoded];
        } catch (InvalidOpenApiSpecException $e) {
            throw $e->withSpecName($specName);
        }
    }

    /** @return array{path: string, extension: string} */
    private function resolveSpecFile(string $specName): array
    {
        $basePath = $this->requireBasePath();

        // Spec names may include trusted nested directories (for example,
        // `bundled/api`) but must never select a parent or an absolute
        // filesystem location. Reject these shapes before checking existence
        // so callers cannot use the exception category as an existence probe.
        if (SpecPath::escapesBase($specName)) {
            throw self::specFileNotFound($specName, $basePath);
        }

        foreach (self::SEARCH_EXTENSIONS as $extension) {
            $candidate = SpecPath::join($basePath, "{$specName}.{$extension}");
            if (!file_exists($candidate)) {
                continue;
            }

            $canonicalCandidate = realpath($candidate);
            $canonicalBase = realpath($basePath);
            if ($canonicalCandidate === false ||
                $canonicalBase === false ||
                !SpecPath::isInsideRoot($canonicalCandidate, $canonicalBase)
            ) {
                throw self::specFileNotFound($specName, $basePath);
            }

            return ['path' => $canonicalCandidate, 'extension' => $extension];
        }

        throw self::specFileNotFound($specName, $basePath);
    }
}
