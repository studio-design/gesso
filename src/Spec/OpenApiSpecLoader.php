<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use const E_USER_WARNING;
use const PHP_URL_HOST;

use Closure;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use stdClass;
use Studio\Gesso\Fuzz\ParameterWireCheck;
use Studio\Gesso\Internal\HttpRefLoader;
use Studio\Gesso\Internal\YamlAvailability;
use Studio\Gesso\Validation\Request\ParameterCollector;
use Studio\Gesso\Validation\Response\ResponseHeaderValidator;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

use function class_exists;
use function in_array;
use function is_string;
use function parse_url;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function trim;

final class OpenApiSpecLoader
{
    // Keep the default here so local specifications never need the HTTP
    // reference loader just to read their configuration.
    public const DEFAULT_MAX_REMOTE_REF_BYTES = 10_485_760;

    // Every static here defaults to null. Before sebastian/global-state 8.0.4
    // and 9.0.2, PHPUnit's static backup resets only the other defaults of a
    // class first loaded inside a test, so one such property would split the
    // configuration in half.
    private static ?SpecRepository $current = null;
    private static ?ClientInterface $httpClient = null;
    private static ?RequestFactoryInterface $requestFactory = null;

    /**
     * Configure the spec loader.
     *
     * Existing cached specs are evicted on every call so a config change
     * (especially flipping `$allowRemoteRefs`) takes effect on the next
     * `load()`. Without this, a previously cached spec resolved under
     * the old policy would silently keep serving.
     *
     * @param string[] $stripPrefixes
     * @param null|ClientInterface $httpClient PSR-18 client used to fetch HTTP(S) `$ref`
     *                                         targets. Required when `$allowRemoteRefs` is true.
     * @param null|RequestFactoryInterface $requestFactory PSR-17 request factory paired
     *                                                     with `$httpClient`. Required when `$allowRemoteRefs` is true.
     * @param bool $allowRemoteRefs Opt-in for HTTP(S) `$ref` resolution. Defaults to false:
     *                              every external HTTP(S) ref throws `RemoteRefDisallowed` so a
     *                              spec can never silently reach the network during tests.
     * @param list<string> $allowedRemoteRefHosts Exact hostnames or IP literals permitted when
     *                                            `$allowRemoteRefs` is true. Ports and URL paths
     *                                            are not accepted. Matching is case-insensitive.
     * @param int $maxRemoteRefBytes Maximum HTTP response-body bytes read for each remote
     *                               document. Must be positive; the default is 10 MiB.
     * @param array<string, RemoteSpecSource|string> $remoteSpecs Map of spec name to an HTTP(S)
     *                                                            entry-document source (issue #407). A plain string is
     *                                                            shorthand for `new RemoteSpecSource($url)`. A mapped
     *                                                            name always loads from its URL and never consults the
     *                                                            filesystem. Requires `$allowRemoteRefs: true`, and every
     *                                                            URL's host must appear in `$allowedRemoteRefHosts`.
     *
     * @throws InvalidArgumentException for any misconfigured pair: `$allowRemoteRefs` true
     *                                  without client/factory, OR client provided without
     *                                  `$allowRemoteRefs` true. Both are surfaced at
     *                                  configure-time so the error never sits silent.
     */
    public static function configure(
        string $basePath,
        array $stripPrefixes = [],
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        bool $allowRemoteRefs = false,
        array $allowedRemoteRefHosts = [],
        int $maxRemoteRefBytes = self::DEFAULT_MAX_REMOTE_REF_BYTES,
        array $remoteSpecs = [],
    ): void {
        if ($allowRemoteRefs && ($httpClient === null || $requestFactory === null)) {
            throw new InvalidArgumentException(
                'OpenApiSpecLoader::configure(): allowRemoteRefs requires both $httpClient '
                . '(PSR-18 ClientInterface) and $requestFactory (PSR-17 RequestFactoryInterface).',
            );
        }

        if (!$allowRemoteRefs && $httpClient !== null) {
            // The user wired a client but forgot to flip the switch.
            // Warning-level signals (E_USER_WARNING) are too easy to
            // suppress (custom error handlers, error_reporting masks);
            // surface as a hard exception so the misconfiguration cannot
            // sit silent. Symmetric with the allowRemoteRefs-without-client
            // check above — both halves of the pairing are enforced.
            throw new InvalidArgumentException(
                'OpenApiSpecLoader::configure(): an HTTP client was provided but '
                . 'allowRemoteRefs is false. HTTP $refs would be rejected silently. '
                . 'Either pass allowRemoteRefs: true, or omit the client entirely.',
            );
        }

        if ($allowRemoteRefs && $allowedRemoteRefHosts === []) {
            throw new InvalidArgumentException(
                'OpenApiSpecLoader::configure(): allowRemoteRefs requires at least one exact host '
                . 'in $allowedRemoteRefHosts.',
            );
        }

        if (!$allowRemoteRefs && $allowedRemoteRefHosts !== []) {
            throw new InvalidArgumentException(
                'OpenApiSpecLoader::configure(): $allowedRemoteRefHosts was provided but '
                . 'allowRemoteRefs is false.',
            );
        }

        if ($maxRemoteRefBytes < 1) {
            throw new InvalidArgumentException(
                'OpenApiSpecLoader::configure(): $maxRemoteRefBytes must be greater than zero.',
            );
        }

        if (!$allowRemoteRefs && $remoteSpecs !== []) {
            throw new InvalidArgumentException(
                'OpenApiSpecLoader::configure(): $remoteSpecs was provided but allowRemoteRefs '
                . 'is false. Remote entry documents share the HTTP $ref opt-in; pass '
                . 'allowRemoteRefs: true together with an HTTP client, request factory, and '
                . 'host allowlist.',
            );
        }

        $allowedRemoteRefHosts = self::normalizeAllowedRemoteRefHosts($allowedRemoteRefHosts);
        $remoteSpecs = self::normalizeRemoteSpecs($remoteSpecs, $allowedRemoteRefHosts);

        self::$current = new SpecRepository(
            self::normalizeConfiguredBasePath($basePath),
            $stripPrefixes,
            $allowRemoteRefs,
            $allowedRemoteRefHosts,
            $maxRemoteRefBytes,
            $remoteSpecs,
        );
        self::$httpClient = $httpClient;
        self::$requestFactory = $requestFactory;
        self::clearSharedPools();
    }

    /**
     * The last configure() call's arguments, or null before any.
     *
     * @internal Restore seam for CoverageReportSubscriber after a test called reset(),
     * and lets the PHPUnit extension replace the base path while keeping bootstrap settings.
     *
     * @return null|array<string, mixed> keyed by configure()'s parameter names
     */
    public static function exportConfiguration(): ?array
    {
        $current = self::$current;

        return $current === null || $current->basePath === null ? null : [
            'basePath' => $current->basePath,
            'stripPrefixes' => $current->stripPrefixes(),
            'httpClient' => self::$httpClient,
            'requestFactory' => self::$requestFactory,
            'allowRemoteRefs' => $current->allowRemoteRefs,
            'allowedRemoteRefHosts' => $current->allowedRemoteRefHosts,
            'maxRemoteRefBytes' => $current->maxRemoteRefBytes,
            'remoteSpecs' => $current->remoteSpecs,
        ];
    }

    public static function getBasePath(): string
    {
        return (self::$current ??= new SpecRepository())->requireBasePath();
    }

    /** @return string[] */
    public static function getStripPrefixes(): array
    {
        return self::$current?->stripPrefixes() ?? [];
    }

    /**
     * @param string[] $stripPrefixes
     *
     * @internal Used by the PHPUnit extension to apply explicit prefixes while
     * preserving bootstrap loader configuration and cached specs. Prefixes
     * affect request path matching only, not spec loading or reference resolution.
     */
    public static function setStripPrefixes(array $stripPrefixes): void
    {
        (self::$current ??= new SpecRepository())->setStripPrefixes($stripPrefixes);
    }

    /**
     * The whole document, with every `$ref` resolved. One that cannot be
     * resolved, anywhere in the document, throws an InvalidOpenApiSpecException.
     *
     * @return array<string, mixed>
     */
    public static function load(string $specName): array
    {
        return (self::$current ??= new SpecRepository())->load($specName, self::$httpClient, self::$requestFactory);
    }

    /**
     * {@see self::load()} for code that reads single operations. A document
     * with a broken `$ref` loads, and each operation that reaches one is an
     * {@see UnresolvedRef}, which the reader must report.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public static function loadConfined(string $specName): array
    {
        return (self::$current ??= new SpecRepository())->loadConfined($specName, self::$httpClient, self::$requestFactory);
    }

    /**
     * @internal Doctor runs in a fresh loader scope and needs both views of the same read.
     *
     * @return array{spec: array<string, mixed>, source: array<string, mixed>}
     */
    public static function readWithSource(string $specName): array
    {
        return (self::$current ??= new SpecRepository())->readWithSource($specName, self::$httpClient, self::$requestFactory);
    }

    /**
     * Clear the cached specs and everything derived from them, keeping
     * basePath and stripPrefixes intact.
     *
     * @internal Used by the PHPUnit extension to free memory after coverage
     * is computed. Production code should not call this — clearing mid-run
     * forces a re-parse on the next {@see self::load()} call.
     */
    public static function clearCache(): void
    {
        self::$current?->clearCache();
        self::clearSharedPools();
    }

    /**
     * {@see OpenApiServerBasePaths::fromSpec()} for a named spec, derived once
     * per cached spec: it walks every operation, and request matching needs
     * it on every request (issue #720).
     *
     * @internal Request path matching only.
     *
     * @return array<string, list<string>>
     */
    public static function serverBasePaths(string $specName): array
    {
        return (self::$current ??= new SpecRepository())->serverBasePaths($specName, self::$httpClient, self::$requestFactory);
    }

    /**
     * The path matcher for a named spec's `paths` keys, the current strip
     * prefixes and its server base paths, built once per cached spec. Held
     * here rather than per validator so a reused validator follows
     * {@see self::configure()}, {@see self::setStripPrefixes()} and
     * {@see self::clearCache()} (issue #887).
     *
     * @internal Request path matching only. A non-object `paths` yields a
     * matcher over no paths; callers report it as malformed first.
     */
    public static function pathMatcher(string $specName): OpenApiPathMatcher
    {
        return (self::$current ??= new SpecRepository())->pathMatcher($specName, self::$httpClient, self::$requestFactory);
    }

    /**
     * {@see OpenApiPathItems::of()} for a named spec, derived once per cached
     * spec so a target never resolves against a spec the loader dropped.
     *
     * @internal
     */
    public static function pathItems(string $specName): OpenApiPathItems
    {
        return (self::$current ??= new SpecRepository())->pathItems($specName, self::$httpClient, self::$requestFactory);
    }

    /**
     * `components.schemas` entries whose `enum` is a JSON object / YAML
     * mapping — malformed, but {@see self::load()} collapses it into a list
     * (`{"0": "red"}` to ["red"], `{}` to []). Recorded at load time after
     * `$ref` resolution, so it covers referenced schemas and a cached spec.
     *
     * @internal Lets EnumDriftAsserter reject object-shaped `enum` keywords.
     *
     * @return array<string, stdClass> component name => the `enum` object
     */
    public static function objectShapedComponentEnums(string $specName): array
    {
        return (self::$current ??= new SpecRepository())->objectShapedComponentEnums($specName, self::$httpClient, self::$requestFactory);
    }

    /**
     * Reset all configuration and cached state. Intended for test isolation
     * between runs.
     *
     * @internal
     */
    public static function reset(): void
    {
        self::$current = null;
        self::$httpClient = null;
        self::$requestFactory = null;
        self::clearSharedPools();
        YamlAvailability::reset();
    }

    /**
     * Run `$work` on a loader with no configuration, then put back the
     * caller's: its loaded specs, configuration and HTTP transport. A command
     * run inside a test uses it, so the suite's loader is as it was afterwards.
     * Nests.
     *
     * @internal
     *
     * @template T
     *
     * @param Closure(): T $work
     * @param bool $clearYamlOverride also lift {@see YamlAvailability}'s test override while `$work` runs
     *
     * @return T
     */
    public static function using(Closure $work, bool $clearYamlOverride = false): mixed
    {
        $saved = [self::$current, self::$httpClient, self::$requestFactory];
        $yamlOverride = YamlAvailability::override();
        [self::$current, self::$httpClient, self::$requestFactory] = [null, null, null];
        self::clearSharedPools();
        if ($clearYamlOverride) {
            YamlAvailability::reset();
        }

        try {
            return $work();
        } finally {
            [self::$current, self::$httpClient, self::$requestFactory] = $saved;
            self::clearSharedPools();
            if ($clearYamlOverride) {
                YamlAvailability::overrideForTesting($yamlOverride);
            }
        }
    }

    /** Process-wide pools whose entries outlive the repository they were built from. */
    private static function clearSharedPools(): void
    {
        OpenApiPathMatcher::clearShared();
        SchemaValidatorRunner::clearShared();
        // Not worth loading: a pool of a class that is not loaded is empty.
        if (class_exists(ParameterWireCheck::class, false)) {
            ParameterWireCheck::clearShared();
        }
        ParameterCollector::clearShared();
        ResponseHeaderValidator::clearShared();
    }

    /**
     * @param array<string, RemoteSpecSource|string> $remoteSpecs
     * @param list<string> $normalizedAllowedHosts already-normalized host allowlist
     *
     * @return array<string, RemoteSpecSource>
     */
    private static function normalizeRemoteSpecs(array $remoteSpecs, array $normalizedAllowedHosts): array
    {
        $normalized = [];
        foreach ($remoteSpecs as $specName => $source) {
            if (trim((string) $specName) === '') {
                throw new InvalidArgumentException(
                    'OpenApiSpecLoader::configure(): $remoteSpecs contains an empty spec name.',
                );
            }

            if (is_string($source)) {
                $source = new RemoteSpecSource($source);
            }

            $host = HttpRefLoader::normalizeHost((string) parse_url($source->url, PHP_URL_HOST));
            if (!in_array($host, $normalizedAllowedHosts, true)) {
                throw new InvalidArgumentException(
                    sprintf(
                        'OpenApiSpecLoader::configure(): remote spec `%s` targets host `%s`, '
                        . 'which is not in $allowedRemoteRefHosts. Add the exact host to the allowlist.',
                        $specName,
                        $host,
                    ),
                );
            }

            $normalized[(string) $specName] = $source;
        }

        return $normalized;
    }

    /**
     * @param list<string> $hosts
     *
     * @return list<string>
     */
    private static function normalizeAllowedRemoteRefHosts(array $hosts): array
    {
        $normalized = [];
        foreach ($hosts as $host) {
            $candidate = HttpRefLoader::normalizeHost($host);
            $isBracketedIpv6 = str_starts_with($candidate, '[') && str_ends_with($candidate, ']');
            if ($candidate === '' ||
                str_contains($candidate, '://') ||
                str_contains($candidate, '/') ||
                str_contains($candidate, '@') ||
                str_contains($candidate, '?') ||
                str_contains($candidate, '#') ||
                (str_contains($candidate, ':') && !$isBracketedIpv6)
            ) {
                throw new InvalidArgumentException(
                    sprintf(
                        'OpenApiSpecLoader::configure(): invalid remote-ref host `%s`; pass a host only, without scheme, port, path, or userinfo.',
                        $host,
                    ),
                );
            }

            if (!in_array($candidate, $normalized, true)) {
                $normalized[] = $candidate;
            }
        }

        return $normalized;
    }

    private static function normalizeConfiguredBasePath(string $path): string
    {
        $trimmed = rtrim($path, '/');
        if ($path !== '' && $trimmed === '') {
            return '/';
        }
        if (preg_match('/^[A-Za-z]:$/', $trimmed) === 1 && str_ends_with($path, '/')) {
            return $trimmed . '/';
        }

        return $trimmed;
    }
}
