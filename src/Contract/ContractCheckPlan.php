<?php

declare(strict_types=1);

namespace Studio\Gesso\Contract;

use InvalidArgumentException;
use Psr\Http\Message\MessageInterface;
use RuntimeException;
use stdClass;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\ExploredOperation;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\ParameterWireCheck;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\Fuzz\RunsOperationHooks;
use Studio\Gesso\Fuzz\SelectsExploredOperations;
use Studio\Gesso\Fuzz\SpecPathsPreflight;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Internal\RejectionProbe;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiPathMatcher;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Request\SecurityRequirementDefect;
use Studio\Gesso\Validation\Request\SecuritySchemeIntrospector;
use Studio\Gesso\Validation\Request\SecurityValidator;
use Throwable;

use function array_diff;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_replace;
use function array_values;
use function count;
use function crc32;
use function explode;
use function get_debug_type;
use function get_object_vars;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_callable;
use function is_int;
use function is_object;
use function is_scalar;
use function is_string;
use function preg_match_all;
use function sprintf;
use function strtolower;
use function strval;

/**
 * Fluent, process-local plan that dispatches named negative contract checks
 * ({@see ContractCheck}) and collects every result into one
 * {@see ContractCheckSummary} instead of failing on the first probe.
 */
final class ContractCheckPlan
{
    use RunsOperationHooks;
    use SelectsExploredOperations;

    /**
     * Value written wherever an `ignored_auth` invalid-credential probe needs
     * a token. Deliberately not a well-formed JWT or key: the probe asks
     * "does the API reject a credential it cannot have issued?".
     */
    private const INVALID_CREDENTIAL = 'gesso-invalid-credential';

    /** Invalid requests per operation for `negative_data_rejection`, each breaking one schema keyword. */
    private const NEGATIVE_CASES_PER_OPERATION = 5;

    /** @var list<ContractCheck> */
    private array $checks = [];

    /** @var array<string, list<int>> keyed by ContractCheck value */
    private array $expectedStatusOverrides = [];

    /** @var array<string, list<int>> keyed by ContractCheck value */
    private array $expectedStatusClassOverrides = [];

    /** @var null|callable(ExploredCase): mixed */
    private $dispatch;

    /** @var null|callable(ExploredOperation): void */
    private $authenticateSecondIdentity;

    /** @var null|callable(ExploredOperation): ?array<string, mixed> */
    private $ownedObject;

    /** True only when the dispatcher was registered through {@see self::dispatchIsolatedUsing()}. */
    private bool $stateIsolated = false;
    private QuerySyntax $querySyntax = QuerySyntax::OpenApi;

    /** @var null|array<string, list<string>> templates grouped by each method name they document, built once per plan */
    private ?array $templatesByDocumentedMethod = null;

    /** @var array<string, ?OpenApiPathMatcher> one collision matcher over every template documenting a method, null when none compile */
    private array $methodMatchers = [];

    public function __construct(
        private readonly string $specName,
        private readonly int $seed,
    ) {}

    /** @param list<ContractCheck> $checks */
    public function checks(array $checks): self
    {
        if ($checks === []) {
            throw new InvalidArgumentException('checks() requires at least one ContractCheck.');
        }

        $deduplicated = [];
        foreach ($checks as $check) {
            $deduplicated[$check->value] = $check;
        }
        $this->checks = array_values($deduplicated);

        return $this;
    }

    /**
     * Replace the check's default expectation
     * ({@see ContractCheck::defaultExpectedStatuses()} plus
     * {@see ContractCheck::defaultExpectedStatusClasses()}) with an exact
     * status list. Overriding either side drops the other side's default, so
     * `expectedStatuses($check, [400])` means exactly 400 — call
     * {@see self::expectedStatusClasses()} as well to keep a class expectation.
     *
     * @param list<int> $statuses
     */
    public function expectedStatuses(ContractCheck $check, array $statuses): self
    {
        if ($statuses === []) {
            throw new InvalidArgumentException('expectedStatuses() requires at least one HTTP status.');
        }
        foreach ($statuses as $status) {
            if ($status < 100 || $status > 599) {
                throw new InvalidArgumentException(sprintf('Expected HTTP status must be between 100 and 599, got %d.', $status));
            }
        }
        $this->expectedStatusOverrides[$check->value] = $statuses;

        return $this;
    }

    /**
     * Replace the check's default expectation with an exact list of status
     * *classes* (`4` matches every 4xx). Same replace-both semantics as
     * {@see self::expectedStatuses()}.
     *
     * @param list<int> $statusClasses
     */
    public function expectedStatusClasses(ContractCheck $check, array $statusClasses): self
    {
        if ($statusClasses === []) {
            throw new InvalidArgumentException('expectedStatusClasses() requires at least one HTTP status class.');
        }
        foreach ($statusClasses as $statusClass) {
            if ($statusClass < 1 || $statusClass > 5) {
                throw new InvalidArgumentException(sprintf('Expected HTTP status class must be between 1 and 5, got %d.', $statusClass));
            }
        }
        $this->expectedStatusClassOverrides[$check->value] = $statusClasses;

        return $this;
    }

    /**
     * The query syntax every probe is written in (default
     * `QuerySyntax::OpenApi`). A dispatcher that sends `$case->uri()` into a
     * PHP application (`Request::create()`, Laravel `call()`) must use
     * `QuerySyntax::Php`, or PHP reads an exploded array as its last element.
     */
    public function querySyntax(QuerySyntax $querySyntax): self
    {
        $this->querySyntax = $querySyntax;

        return $this;
    }

    /** @param callable(ExploredCase): mixed $callback */
    public function dispatchUsing(callable $callback): self
    {
        $this->dispatch = $callback;
        $this->stateIsolated = false;

        return $this;
    }

    /**
     * Register the dispatcher *and* contract that every dispatch it performs
     * starts from state indistinguishable from the one before it — a
     * transaction rolled back around each call, a database refreshed per call,
     * or a fixture rebuilt per call.
     *
     * Checks whose probes are only meaningful under that contract
     * (`missing_required_header`) are skipped on state-changing methods unless
     * the dispatcher was registered here; {@see self::dispatchUsing()} is the
     * dispatcher without the contract and keeps those methods skipped. This is
     * a promise the plan cannot verify — a repeated request answering the same
     * status does not prove the first one left nothing behind, since an
     * idempotent create returns the same 201 twice while the row it created
     * stays. Only make it where the isolation is actually implemented.
     *
     * @param callable(ExploredCase): mixed $callback
     */
    public function dispatchIsolatedUsing(callable $callback): self
    {
        $this->dispatch = $callback;
        $this->stateIsolated = true;

        return $this;
    }

    /**
     * Authenticate as an identity that does not own the object
     * {@see self::ownedObjectUsing()} names. Only `object_level_authorization`
     * uses it, in place of `authenticateUsing()` for its probe.
     *
     * @param callable(ExploredOperation): void $callback
     */
    public function authenticateSecondIdentityUsing(callable $callback): self
    {
        $this->authenticateSecondIdentity = $callback;

        return $this;
    }

    /**
     * Path parameter values, keyed by placeholder name, that address an object
     * the `authenticateUsing()` identity owns; null skips the operation. Only
     * `object_level_authorization` calls it, once per operation and outside
     * the setUp/tearDown hooks. The spec cannot say who owns what, so the
     * suite has to.
     *
     * @param callable(ExploredOperation): ?array<string, mixed> $callback
     */
    public function ownedObjectUsing(callable $callback): self
    {
        $this->ownedObject = $callback;

        return $this;
    }

    public function report(): ContractCheckSummary
    {
        if ($this->dispatch === null) {
            throw new InvalidArgumentException('The contract check plan requires dispatchUsing() or dispatchIsolatedUsing() before report().');
        }
        if ($this->checks === []) {
            throw new InvalidArgumentException('The contract check plan requires checks() with at least one check before report().');
        }

        $spec = OpenApiSpecLoader::load($this->specName);
        $paths = SpecPathsPreflight::validatedPaths($this->specName, $spec);

        $failures = [];
        $skips = [];
        /** @var array<string, true> */
        $probedPathSet = [];
        $dispatchedProbes = 0;
        $selected = 0;

        foreach ($paths as $path => $pathItem) {
            foreach ($this->checks as $check) {
                $derivedSeed = $this->derivedSeed($check, $path);
                $matching = [];
                foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                    $operation = ExploredOperation::fromDeclaration(
                        $this->specName,
                        $path,
                        $declared['method'],
                        $declared['operation'],
                        $derivedSeed,
                    );
                    if ($this->matchesFilters($operation)) {
                        $matching[] = [$operation, is_array($declared['operation']) ? $declared['operation'] : []];
                    }
                }
                if ($matching === []) {
                    continue;
                }
                $selected += count($matching);

                $probes = match ($check) {
                    ContractCheck::IgnoredAuth => $this->buildIgnoredAuthProbes($check, $path, $spec, $matching, $derivedSeed, $skips),
                    ContractCheck::MissingRequiredHeader => $this->buildMissingRequiredHeaderProbes($check, $path, $matching, $derivedSeed, $skips, $probedPathSet, $dispatchedProbes),
                    ContractCheck::UnsupportedMethod => $this->buildUnsupportedMethodProbes($check, $path, $pathItem, $matching, $derivedSeed, $skips, $paths),
                    ContractCheck::NegativeDataRejection => $this->buildNegativeDataProbes($check, $path, $matching, $derivedSeed, $skips, $probedPathSet, $dispatchedProbes),
                    ContractCheck::PositiveDataAcceptance => $this->buildPositiveDataProbes($check, $path, $matching, $derivedSeed, $skips),
                    ContractCheck::ObjectLevelAuthorization => $this->buildObjectLevelAuthorizationProbes($check, $path, $spec, $matching, $derivedSeed, $skips, $probedPathSet, $dispatchedProbes),
                };

                [$expected, $expectedClasses] = $this->expectationFor($check);
                foreach ($probes as $probe) {
                    $probedPathSet[$path] = true;

                    [$actualStatus, $response] = $this->dispatchProbe($check, $probe, $derivedSeed);
                    $dispatchedProbes++;

                    $reason = null;
                    if (in_array($actualStatus, $expected, true) || in_array(intdiv($actualStatus, 100), $expectedClasses, true)) {
                        // RFC 9110 §15.5.6: a 405 MUST carry an Allow header.
                        // Only a response object can show its headers.
                        if ($check !== ContractCheck::UnsupportedMethod || $actualStatus !== 405 || self::allowHeaderOf($response) !== '') {
                            continue;
                        }
                        $reason = '405 without the Allow header RFC 9110 requires, listing the methods the path supports';
                    }
                    $failures[] = new ContractCheckFailure(
                        $check,
                        $probe->case->method->value,
                        $path,
                        $probe->operationId,
                        $expected,
                        $actualStatus,
                        $probe->case,
                        $expectedClasses,
                        $probe->mutation,
                        $reason,
                    );
                }
            }
        }

        if ($selected === 0) {
            throw new InvalidArgumentException(sprintf(
                "Contract checks matched no operations in spec '%s'.",
                $this->specName,
            ));
        }

        return new ContractCheckSummary(count($probedPathSet), $dispatchedProbes, $failures, $skips);
    }

    /**
     * Whether the operation's effective `security` actually demands
     * credentials. Resolution precedence lives in
     * {@see SecurityValidator::effectiveSecurity()} so the probe and the
     * runtime validator cannot disagree about which declaration wins.
     *
     * A malformed declaration is a hard error here for the same reason it is
     * one in {@see SecurityValidator::validate()}: reading `security:
     * "not-a-list"` as "no authentication required" would turn a broken spec
     * into a green run with zero probes — the silent pass this check exists to
     * eliminate. Only the two well-formed spellings of "no credentials needed"
     * return false.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $rawOperation
     *
     * @throws InvalidArgumentException when the effective `security` node is malformed
     */
    private static function requiresAuthentication(ContractCheck $check, array $spec, array $rawOperation, ExploredOperation $operation): bool
    {
        $security = SecurityValidator::effectiveSecurity($spec, $rawOperation);
        if ($security === null) {
            return false;
        }
        if (!is_array($security) || !array_is_list($security)) {
            throw new InvalidArgumentException(self::malformedSecurityMessage(
                $check,
                $operation,
                sprintf('operation/root-level `security` must be a list of requirement objects, got %s.', get_debug_type($security)),
            ));
        }
        // An explicit `security: []` opts the operation out of authentication.
        if ($security === []) {
            return false;
        }

        $schemes = $spec['components']['securitySchemes'] ?? null;

        foreach ($security as $entryIndex => $entry) {
            // An empty requirement object is how OAS spells "credentials are
            // optional for this operation". Empty objects survive decoding as
            // stdClass (see SpecDocumentDecoder), so an empty *array* entry is
            // a JSON `[]` where an object belongs — malformed, exactly as the
            // runtime validator reads it.
            if ($entry instanceof stdClass) {
                if (get_object_vars($entry) === []) {
                    return false;
                }

                continue;
            }
            if (!is_array($entry) || $entry === []) {
                throw new InvalidArgumentException(self::malformedSecurityMessage($check, $operation, sprintf(
                    'security requirement at index %s must be an object mapping scheme names to scope arrays, got %s.',
                    (string) $entryIndex,
                    $entry === [] ? 'an empty array' : get_debug_type($entry),
                )));
            }

            // Inside the entry, defer to the runtime validator's structural
            // rules rather than re-deriving a subset of them: non-list scopes,
            // non-string scope items, undefined scheme names, and malformed
            // scheme definitions are all hard errors there, and a probe built
            // on a declaration the validator rejects proves nothing.
            foreach ($entry as $schemeName => $scopes) {
                $defects = SecurityValidator::inspectRequirementPair($schemeName, $scopes, $schemes)['defects'];
                if ($defects !== []) {
                    throw new InvalidArgumentException(self::malformedSecurityMessage(
                        $check,
                        $operation,
                        implode(' ', array_map(self::describeSecurityDefect(...), $defects)),
                    ));
                }
            }
        }

        return true;
    }

    private static function describeSecurityDefect(SecurityRequirementDefect $defect): string
    {
        return match ($defect->kind) {
            SecurityRequirementDefect::SCHEME_NAME_NOT_STRING => sprintf(
                'a security scheme name must be a string, got %s.',
                $defect->actualType,
            ),
            SecurityRequirementDefect::SCOPES_NOT_LIST => sprintf(
                "security requirement '%s' scopes must be a list of strings, got %s.",
                $defect->schemeName,
                $defect->actualType,
            ),
            SecurityRequirementDefect::SCOPE_NOT_STRING => sprintf(
                "security requirement '%s' scope at index %d must be a string, got %s.",
                $defect->schemeName,
                $defect->scopeIndex,
                $defect->actualType,
            ),
            SecurityRequirementDefect::UNDEFINED_SCHEME => sprintf(
                "security requirement references undefined scheme '%s' — add it under components.securitySchemes.",
                $defect->schemeName,
            ),
            default => sprintf(
                "security scheme '%s' is malformed: %s",
                $defect->schemeName,
                $defect->reason,
            ),
        };
    }

    private static function malformedSecurityMessage(ContractCheck $check, ExploredOperation $operation, string $reason): string
    {
        return sprintf(
            "%s cannot decide whether %s '%s' requires authentication: %s Fix the spec — reading a malformed declaration as \"no authentication required\" would silently probe nothing.",
            $check->value,
            $operation->method,
            $operation->path,
            $reason,
        );
    }

    /**
     * Strip credentials the generated case might carry. `Authorization` never
     * reaches a generated case (ParameterCollector drops it per OAS
     * §4.7.12.1), but an `apiKey` scheme can share its name with a declared
     * header or query parameter, and a probe that quietly ships one would not
     * be testing unauthenticated access at all.
     *
     * @param list<array{kind: 'apiKey', in: 'cookie'|'header'|'query', name: string}|array{kind: 'bearer'}> $credentials
     */
    private static function withoutCredentials(ExploredCase $case, array $credentials): ExploredCase
    {
        $headers = $case->headers;
        $query = $case->query;
        $cookies = $case->cookies;

        foreach ($credentials as $credential) {
            if ($credential['kind'] !== 'apiKey') {
                continue;
            }
            if ($credential['in'] === 'header') {
                foreach (array_keys($headers) as $name) {
                    if (strtolower($name) === strtolower($credential['name'])) {
                        unset($headers[$name]);
                    }
                }
            } elseif ($credential['in'] === 'query') {
                unset($query[$credential['name']]);
            } else {
                unset($cookies[$credential['name']]);
            }
        }

        return $case->withHeaders($headers)->withQuery($query)->withCookies($cookies);
    }

    /**
     * Write {@see self::INVALID_CREDENTIAL} into every credential location the
     * operation declares. All of them, not one: an AND-style requirement entry
     * is only exercised when each of its schemes is present-but-wrong.
     *
     * @param list<array{kind: 'apiKey', in: 'cookie'|'header'|'query', name: string}|array{kind: 'bearer'}> $credentials
     */
    private static function withInvalidCredentials(ExploredCase $case, array $credentials): ExploredCase
    {
        $headers = $case->headers;
        $query = $case->query;
        $cookies = $case->cookies;

        foreach ($credentials as $credential) {
            if ($credential['kind'] === 'bearer') {
                $headers['Authorization'] = 'Bearer ' . self::INVALID_CREDENTIAL;

                continue;
            }
            if ($credential['in'] === 'header') {
                $headers[$credential['name']] = self::INVALID_CREDENTIAL;
            } elseif ($credential['in'] === 'query') {
                $query[$credential['name']] = self::INVALID_CREDENTIAL;
            } else {
                // A `Cookie:` request header is the wire form, but test clients
                // build cookies from a separate argument, so writing the header
                // alone would leave `$request->cookie(...)` empty and the probe
                // indistinguishable from the no-credential one.
                $cookies[$credential['name']] = self::INVALID_CREDENTIAL;
            }
        }

        return $case->withHeaders($headers)->withQuery($query)->withCookies($cookies);
    }

    private static function sharedQueryCredentialReason(string $name, string $probe): string
    {
        return sprintf(
            "Another parameter sends the query key '%s' of the credential, so the %s probe cannot control whether the credential is present; the probe was not dispatched.",
            $name,
            $probe,
        );
    }

    /**
     * RFC 9110 §9.2.1 safe methods, restricted to the explorer's set. `QUERY`
     * is safe by design (draft-ietf-httpbis-safe-method-w-body); `HEAD`,
     * `OPTIONS`, and `TRACE` are safe too but the explorer never generates them.
     */
    private static function isSafeMethod(string $method): bool
    {
        return in_array($method, ['GET', 'QUERY'], true);
    }

    /**
     * Turn a dispatch return value into an HTTP status code. Duck-typing
     * `getStatusCode()` covers PSR-7 responses, Symfony's Response, and
     * Laravel's TestResponse (a `__call` proxy) without a framework dependency.
     */
    private static function statusOf(mixed $response): int
    {
        if (is_int($response)) {
            return $response;
        }

        if (is_object($response) && is_callable([$response, 'getStatusCode'])) {
            $status = $response->getStatusCode();
            if (is_int($status)) {
                return $status;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Contract check dispatchUsing() must return an int status code, a PSR-7 response, or an object exposing getStatusCode(): int — got %s.',
            get_debug_type($response),
        ));
    }

    /**
     * The `Allow` header of a dispatched response, '' when it has none, or
     * null when the dispatcher returned only a status code.
     */
    private static function allowHeaderOf(mixed $response): ?string
    {
        if ($response instanceof MessageInterface) {
            return $response->getHeaderLine('Allow');
        }
        $headers = is_object($response) && isset($response->headers) ? $response->headers : null;
        if (is_object($headers) && is_callable([$headers, 'get'])) {
            $allow = $headers->get('Allow');

            return is_string($allow) ? $allow : '';
        }

        return null;
    }

    /**
     * @param list<string> $placeholders
     *
     * @throws InvalidArgumentException when the values cannot address the object
     */
    private static function assertOwnedObject(mixed $owned, array $placeholders, ExploredOperation $operation): void
    {
        if (!is_array($owned) || $owned === []) {
            throw new InvalidArgumentException(sprintf(
                "ownedObjectUsing() must return null or a non-empty map of path parameter values for %s '%s', got %s.",
                $operation->method,
                $operation->path,
                is_array($owned) ? 'an empty array' : get_debug_type($owned),
            ));
        }
        $unknown = array_diff(array_map(strval(...), array_keys($owned)), $placeholders);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                "ownedObjectUsing() returned '%s' for %s '%s', which has only the path parameters '%s'.",
                implode("', '", $unknown),
                $operation->method,
                $operation->path,
                implode("', '", $placeholders),
            ));
        }
        // A generated value would fill the gap with an object nobody owns.
        $missing = array_diff($placeholders, array_map(strval(...), array_keys($owned)));
        if ($missing !== []) {
            throw new InvalidArgumentException(sprintf(
                "ownedObjectUsing() returned no value for '%s' of %s '%s'; every path parameter must address the owned object.",
                implode("', '", $missing),
                $operation->method,
                $operation->path,
            ));
        }
        foreach ($owned as $name => $value) {
            if (!is_scalar($value) || $value === '') {
                throw new InvalidArgumentException(sprintf(
                    "ownedObjectUsing() returned %s for '%s' of %s '%s'; a path parameter value must be a non-empty scalar.",
                    $value === '' ? 'an empty string' : get_debug_type($value),
                    (string) $name,
                    $operation->method,
                    $operation->path,
                ));
            }
        }
    }

    /**
     * The name of a query credential whose key the probe, as its receiver
     * reads it, does not carry as intended: present without credentials
     * (`$expected === null`), or not exactly `$expected`. Another parameter
     * can send the same key — an exploded object's property, or a name PHP
     * rewrites (`api.key` → `api_key`).
     *
     * @param list<array{kind: 'apiKey', in: 'cookie'|'header'|'query', name: string}|array{kind: 'bearer'}> $credentials
     */
    private function queryCredentialSentByAnother(ExploredCase $probe, array $credentials, ?string $expected): ?string
    {
        $parts = explode('?', $probe->uri(), 2);
        $query = ParameterWireCheck::readQuery($parts[1] ?? '', $this->querySyntax);
        foreach ($credentials as $credential) {
            if ($credential['kind'] !== 'apiKey' || $credential['in'] !== 'query') {
                continue;
            }
            $sent = $query[$credential['name']] ?? null;
            if ($expected === null ? $sent !== null : $sent !== $expected) {
                return $credential['name'];
            }
        }

        return null;
    }

    private function derivedSeed(ContractCheck $check, string $path): int
    {
        return crc32(implode("\0", [$this->specName, $check->value, $path, (string) $this->seed])) & 0x7fffffff;
    }

    /**
     * Pass statuses and status classes for one check. An override on either
     * side replaces the whole default expectation, so an exact
     * `expectedStatuses()` list is not silently widened by the check's default
     * class (and vice versa).
     *
     * @return array{list<int>, list<int>}
     */
    private function expectationFor(ContractCheck $check): array
    {
        $statuses = $this->expectedStatusOverrides[$check->value] ?? null;
        $classes = $this->expectedStatusClassOverrides[$check->value] ?? null;

        if ($statuses === null && $classes === null) {
            return [$check->defaultExpectedStatuses(), $check->defaultExpectedStatusClasses()];
        }

        return [$statuses ?? [], $classes ?? []];
    }

    /**
     * Probe every selected operation that actually requires authentication
     * twice: once with no credentials at all, once with credentials the API
     * cannot have issued. Both probes bypass the plan's `authenticateUsing()`
     * hook — running it would hand the request the very credentials the check
     * exists to withhold.
     *
     * Operations with no effective `security`, or whose requirement list
     * contains an empty entry (the OAS spelling of "credentials optional
     * here"), are skipped: there is no enforcement to ignore.
     *
     * The invalid-credential probe needs to know *where* a credential goes,
     * which {@see SecuritySchemeIntrospector} answers only for the schemes
     * this library can locate (`http` + `bearer`, `apiKey`). Operations
     * secured solely by oauth2 / openIdConnect / mutualTLS / http-basic-style
     * schemes get the no-credential probe plus a skip for the other one,
     * rather than a fabricated credential in a guessed location.
     *
     * @param array<string, mixed> $spec
     * @param non-empty-list<array{ExploredOperation, array<string, mixed>}> $matching
     * @param list<ContractCheckSkip> $skips
     *
     * @return list<ContractCheckProbe>
     */
    private function buildIgnoredAuthProbes(
        ContractCheck $check,
        string $path,
        array $spec,
        array $matching,
        int $derivedSeed,
        array &$skips,
    ): array {
        $probes = [];

        foreach ($matching as [$operation, $rawOperation]) {
            if (!self::requiresAuthentication($check, $spec, $rawOperation, $operation)) {
                $skips[] = new ContractCheckSkip(
                    $check,
                    $path,
                    $operation->method,
                    'Operation has no effective security requirement (or declares an entry permitting unauthenticated access); there is no authentication to ignore.',
                );

                continue;
            }
            if (!$this->supportsExplorerMethod($check, $path, $operation, $skips)) {
                continue;
            }

            $case = $this->validCaseFor($check, $path, $operation, $derivedSeed, $skips);
            if ($case === null) {
                continue;
            }

            $credentials = (new SecuritySchemeIntrospector())->injectableCredentialsFor($spec, $rawOperation);
            $unauthenticated = self::withoutCredentials($case, $credentials);
            $shared = $this->queryCredentialSentByAnother($unauthenticated, $credentials, null);
            if ($shared !== null) {
                $skips[] = new ContractCheckSkip($check, $path, $operation->method, self::sharedQueryCredentialReason($shared, 'no-credential'));

                continue;
            }
            $probes[] = new ContractCheckProbe(
                $unauthenticated,
                $operation,
                $operation->operationId,
                'no credentials',
                authenticate: false,
            );

            if ($credentials === []) {
                $skips[] = new ContractCheckSkip(
                    $check,
                    $path,
                    $operation->method,
                    'No credential location this library can synthesize (the operation is secured only by oauth2 / openIdConnect / mutualTLS / non-bearer http schemes), so the invalid-credential probe was not dispatched; the no-credential probe still ran.',
                );

                continue;
            }

            $invalid = self::withInvalidCredentials($unauthenticated, $credentials);
            $shared = $this->queryCredentialSentByAnother($invalid, $credentials, self::INVALID_CREDENTIAL);
            if ($shared !== null) {
                $skips[] = new ContractCheckSkip($check, $path, $operation->method, self::sharedQueryCredentialReason($shared, 'invalid-credential'));

                continue;
            }
            $probes[] = new ContractCheckProbe(
                $invalid,
                $operation,
                $operation->operationId,
                'invalid credentials',
                authenticate: false,
            );
        }

        return $probes;
    }

    /**
     * One probe per `required: true` header parameter, each omitting exactly
     * that header from an otherwise-valid case so the failing status names the
     * header that was not enforced.
     *
     * Every omission probe is gated behind a control request: the *unmutated*
     * valid case, dispatched first and required to answer 2xx. Accepting any
     * 4xx is only meaningful once the un-omitted request is known to reach the
     * handler — otherwise an operation that never enforces the header still
     * "passes" because the request was rejected for an unrelated reason (no
     * credentials configured, a missing fixture, a 404, a redirect to a login
     * page). A control that does not answer 2xx skips the operation with the
     * observed status in the reason rather than scoring it green.
     *
     * State-changing methods are skipped before anything is dispatched unless
     * the caller registered the dispatcher through
     * {@see self::dispatchIsolatedUsing()}, because the control's own side
     * effect would otherwise answer the probes.
     *
     * @param non-empty-list<array{ExploredOperation, array<string, mixed>}> $matching
     * @param list<ContractCheckSkip> $skips
     * @param array<string, true> $probedPathSet
     *
     * @return list<ContractCheckProbe>
     */
    private function buildMissingRequiredHeaderProbes(
        ContractCheck $check,
        string $path,
        array $matching,
        int $derivedSeed,
        array &$skips,
        array &$probedPathSet,
        int &$dispatchedProbes,
    ): array {
        $probes = [];

        foreach ($matching as [$operation, $_rawOperation]) {
            if (!$this->supportsExplorerMethod($check, $path, $operation, $skips)) {
                continue;
            }

            try {
                $requiredHeaders = OpenApiEndpointExplorer::requiredHeaderNames($this->specName, $operation->method, $operation->path);
            } catch (InvalidArgumentException $e) {
                $skips[] = new ContractCheckSkip($check, $path, $operation->method, $e->getMessage());

                continue;
            }
            if ($requiredHeaders === []) {
                $skips[] = new ContractCheckSkip(
                    $check,
                    $path,
                    $operation->method,
                    'Operation declares no required in:header parameter; there is nothing to omit.',
                );

                continue;
            }
            // Decided before the control request, so an operation with only
            // headers the client supplies dispatches nothing.
            $omittable = [];
            foreach ($requiredHeaders as $name) {
                if (ParameterWireCheck::suppliesHeader($name, $this->querySyntax)) {
                    $skips[] = new ContractCheckSkip($check, $path, $operation->method, sprintf(
                        "Required header '%s' is supplied by the HTTP %s, so it cannot be omitted.",
                        $name,
                        in_array(strtolower($name), ParameterWireCheck::TRANSPORT_HEADERS, true) ? 'transport' : 'test client (Request::create())',
                    ));
                } else {
                    $omittable[] = $name;
                }
            }
            if ($omittable === []) {
                continue;
            }

            if ($this->skipsStateChange($check, $path, $operation, 'omission probes', 'header enforcement', $skips)) {
                continue;
            }

            // Deferred until a header is known to exist: generating a full
            // valid case can skip an operation whose body is not synthesizable,
            // and that skip would be noise for an operation this check has no
            // work for anyway.
            $case = $this->validCaseFor($check, $path, $operation, $derivedSeed, $skips);
            if ($case === null || !$this->controlSucceeds($check, $path, $operation, $case, $derivedSeed, 'header enforcement', 'omission probe', $skips, $probedPathSet, $dispatchedProbes)) {
                continue;
            }

            foreach ($omittable as $name) {
                if (!array_key_exists($name, $case->headers)) {
                    $skips[] = new ContractCheckSkip($check, $path, $operation->method, sprintf(
                        "Required header parameter '%s' has no generated value, so there is nothing to omit.",
                        $name,
                    ));

                    continue;
                }

                $headers = $case->headers;
                unset($headers[$name]);
                $probes[] = new ContractCheckProbe(
                    $case->withHeaders($headers),
                    $operation,
                    $operation->operationId,
                    sprintf("omitted required header '%s'", $name),
                );
            }
        }

        return $probes;
    }

    /**
     * Skip a state-changing operation unless the dispatcher is isolated.
     *
     * The control and each probe are separate dispatches against the same
     * resource, so on a state-changing method the control's own effect can
     * answer the probes: a duplicate create is a 409, an already-deleted
     * resource is a 404, and both sit inside the 4xx class these checks
     * accept.
     *
     * Nothing observable from here distinguishes an isolated dispatcher from
     * a leaky one. Repeating the control does not: an idempotent create
     * answers 201 twice and still leaves the row behind, so the next probe
     * collides with it. So the default is to skip, and the only way in is the
     * caller stating the contract on the dispatcher that has to honour it.
     *
     * @param list<ContractCheckSkip> $skips
     */
    private function skipsStateChange(ContractCheck $check, string $path, ExploredOperation $operation, string $probes, string $enforcement, array &$skips): bool
    {
        if (self::isSafeMethod($operation->method) || $this->stateIsolated) {
            return false;
        }
        $skips[] = new ContractCheckSkip($check, $path, $operation->method, sprintf(
            "%s changes state, and each probe is a separate dispatch: without state isolation the control's own side effect answers the %s (a duplicate-create 409 or an already-deleted 404 is a 4xx too) instead of %s. Register the dispatcher with dispatchIsolatedUsing() once every dispatch really is isolated, or excludeMethods(['%s']).",
            $operation->method,
            $probes,
            $enforcement,
            $operation->method,
        ));

        return true;
    }

    /**
     * Dispatch the unmutated valid case as a control and require a 2xx.
     *
     * Accepting any 4xx from a probe is only meaningful once the unmutated
     * request is known to reach the handler — otherwise an operation that
     * enforces nothing still "passes" because the request was rejected for an
     * unrelated reason (no credentials configured, a missing fixture, a 404,
     * a redirect to a login page). A 3xx does not qualify: an unauthenticated
     * non-JSON request in Laravel is answered with a 302 to the login page.
     *
     * @param list<ContractCheckSkip> $skips
     * @param array<string, true> $probedPathSet
     */
    private function controlSucceeds(
        ContractCheck $check,
        string $path,
        ExploredOperation $operation,
        ExploredCase $case,
        int $derivedSeed,
        string $enforcement,
        string $probe,
        array &$skips,
        array &$probedPathSet,
        int &$dispatchedProbes,
    ): bool {
        $probedPathSet[$path] = true;
        [$controlStatus] = $this->dispatchProbe($check, new ContractCheckProbe(
            $case,
            $operation,
            $operation->operationId,
            'control: unmutated valid request',
            conforming: true,
        ), $derivedSeed);
        $dispatchedProbes++;

        if ($controlStatus >= 200 && $controlStatus < 300) {
            return true;
        }
        $skips[] = new ContractCheckSkip($check, $path, $operation->method, sprintf(
            'The unmutated valid request answered %d rather than a 2xx, so it is not known to have reached the handler whose %s this check tests; every %s would have been scored against an unrelated response. Configure setUpUsing()/authenticateUsing() so the valid request succeeds.',
            $controlStatus,
            $enforcement,
            $probe,
        ));

        return false;
    }

    /**
     * Requests that each break one schema keyword of an otherwise valid case,
     * gated behind a 2xx control like `missing_required_header`, so a 4xx
     * means the input was rejected rather than the request.
     *
     * @param non-empty-list<array{ExploredOperation, array<string, mixed>}> $matching
     * @param list<ContractCheckSkip> $skips
     * @param array<string, true> $probedPathSet
     *
     * @return list<ContractCheckProbe>
     */
    private function buildNegativeDataProbes(
        ContractCheck $check,
        string $path,
        array $matching,
        int $derivedSeed,
        array &$skips,
        array &$probedPathSet,
        int &$dispatchedProbes,
    ): array {
        $probes = [];
        foreach ($matching as [$operation, $_rawOperation]) {
            if (!$this->supportsExplorerMethod($check, $path, $operation, $skips) ||
                $this->skipsStateChange($check, $path, $operation, 'invalid-data probes', 'input validation', $skips)) {
                continue;
            }

            try {
                $invalid = OpenApiEndpointExplorer::exploreInvalid($this->specName, $operation->method, $operation->path, [4], self::NEGATIVE_CASES_PER_OPERATION, $derivedSeed, $this->querySyntax)->cases;
            } catch (InvalidArgumentException $e) {
                $skips[] = new ContractCheckSkip($check, $path, $operation->method, $e->getMessage());

                continue;
            } catch (Throwable $e) {
                throw new RuntimeException($this->generationFailureMessage($check, $operation, $derivedSeed, $e), 0, $e);
            }
            $case = $this->validCaseFor($check, $path, $operation, $derivedSeed, $skips);
            if ($case === null || !$this->controlSucceeds($check, $path, $operation, $case, $derivedSeed, 'input validation', 'invalid-data probe', $skips, $probedPathSet, $dispatchedProbes)) {
                continue;
            }
            foreach ($invalid as $invalidCase) {
                $probes[] = new ContractCheckProbe(
                    $invalidCase,
                    $operation,
                    $operation->operationId,
                    sprintf('invalid %s: %s', $invalidCase->targetPointer ?? 'input', $invalidCase->targetKeyword ?? 'schema'),
                );
            }
        }

        return $probes;
    }

    /**
     * One valid request per operation, which must not be rejected.
     *
     * @param non-empty-list<array{ExploredOperation, array<string, mixed>}> $matching
     * @param list<ContractCheckSkip> $skips
     *
     * @return list<ContractCheckProbe>
     */
    private function buildPositiveDataProbes(ContractCheck $check, string $path, array $matching, int $derivedSeed, array &$skips): array
    {
        $probes = [];
        foreach ($matching as [$operation, $_rawOperation]) {
            if (!$this->supportsExplorerMethod($check, $path, $operation, $skips)) {
                continue;
            }
            $case = $this->validCaseFor($check, $path, $operation, $derivedSeed, $skips);
            if ($case !== null) {
                $probes[] = new ContractCheckProbe($case, $operation, $operation->operationId, 'valid request', conforming: true);
            }
        }

        return $probes;
    }

    /**
     * The control request sends the first identity to an object it owns; the
     * probe sends the second identity to the same object and must be refused.
     * Only operations whose answer the spec ties to the caller (effective
     * `security`) and to one object (a path parameter) qualify — see ADR 0007,
     * amendment of 2026-12-17.
     *
     * @param array<string, mixed> $spec
     * @param non-empty-list<array{ExploredOperation, array<string, mixed>}> $matching
     * @param list<ContractCheckSkip> $skips
     * @param array<string, true> $probedPathSet
     *
     * @return list<ContractCheckProbe>
     */
    private function buildObjectLevelAuthorizationProbes(
        ContractCheck $check,
        string $path,
        array $spec,
        array $matching,
        int $derivedSeed,
        array &$skips,
        array &$probedPathSet,
        int &$dispatchedProbes,
    ): array {
        $probes = [];
        foreach ($matching as [$operation, $rawOperation]) {
            if (!self::requiresAuthentication($check, $spec, $rawOperation, $operation)) {
                $skips[] = new ContractCheckSkip($check, $path, $operation->method, 'Operation has no effective security requirement (or declares an entry permitting unauthenticated access); its answer does not depend on the caller.');

                continue;
            }
            preg_match_all('/\{([^{}]+)\}/', $operation->path, $placeholders);
            if ($placeholders[1] === []) {
                $skips[] = new ContractCheckSkip($check, $path, $operation->method, 'The operation has no path parameter, so it does not address one object.');

                continue;
            }
            $missingHooks = array_keys(array_filter([
                'authenticateUsing()' => $this->authenticate === null,
                'authenticateSecondIdentityUsing()' => $this->authenticateSecondIdentity === null,
                'ownedObjectUsing()' => $this->ownedObject === null,
            ]));
            if ($missingHooks !== []) {
                $skips[] = new ContractCheckSkip($check, $path, $operation->method, sprintf(
                    'The check needs two identities and an object the first one owns; register %s.',
                    implode(', ', $missingHooks),
                ));

                continue;
            }
            if (!$this->supportsExplorerMethod($check, $path, $operation, $skips) ||
                $this->skipsStateChange($check, $path, $operation, 'second-identity probe', 'object-level authorization', $skips)) {
                continue;
            }

            $owned = ($this->ownedObject)($operation);
            if ($owned === null) {
                $skips[] = new ContractCheckSkip($check, $path, $operation->method, 'ownedObjectUsing() returned null, so there is no object of the first identity to request.');

                continue;
            }
            self::assertOwnedObject($owned, $placeholders[1], $operation);

            $case = $this->validCaseFor($check, $path, $operation, $derivedSeed, $skips);
            if ($case === null) {
                continue;
            }
            $case = $case->withPathParams(array_replace($case->pathParams, $owned));
            if (!$this->controlSucceeds($check, $path, $operation, $case, $derivedSeed, 'object-level authorization', 'second-identity probe', $skips, $probedPathSet, $dispatchedProbes)) {
                continue;
            }
            $probes[] = new ContractCheckProbe(
                $case,
                $operation,
                $operation->operationId,
                'second identity, object owned by the first',
                authenticate: false,
                secondIdentity: true,
            );
        }

        return $probes;
    }

    /** @param list<ContractCheckSkip> $skips */
    private function supportsExplorerMethod(ContractCheck $check, string $path, ExploredOperation $operation, array &$skips): bool
    {
        if (HttpMethod::tryFrom($operation->method) !== null) {
            return true;
        }

        $skips[] = new ContractCheckSkip($check, $path, $operation->method, sprintf(
            'HTTP method is not supported by the explorer. Supported: %s.',
            HttpMethod::listOfValues(),
        ));

        return false;
    }

    /**
     * First valid case for a documented operation, or null with a recorded
     * skip when its inputs cannot be synthesized. Unlike the
     * `unsupported_method` probe, the per-operation checks dispatch the
     * documented request itself, so body and parameter generatability really
     * does gate them.
     *
     * @param list<ContractCheckSkip> $skips
     */
    private function validCaseFor(
        ContractCheck $check,
        string $path,
        ExploredOperation $operation,
        int $derivedSeed,
        array &$skips,
    ): ?ExploredCase {
        try {
            $cases = OpenApiEndpointExplorer::explore($this->specName, $operation->method, $operation->path, 1, $derivedSeed, $this->querySyntax);
        } catch (InvalidArgumentException $e) {
            $skips[] = new ContractCheckSkip($check, $path, $operation->method, $e->getMessage());

            return null;
        } catch (Throwable $e) {
            throw new RuntimeException($this->generationFailureMessage($check, $operation, $derivedSeed, $e), 0, $e);
        }

        return $cases->cases[0];
    }

    /**
     * Choose one undocumented explorable method for the path and build the
     * probe case from a documented operation's concrete path parameters. The
     * probe sends no body, query, or headers, so only path-parameter
     * generatability gates it — a documented operation whose request body or
     * other inputs cannot be synthesized must not cause a skip (issue #439).
     * `additionalOperations` names are never probed themselves (case-sensitive
     * custom methods), but every declared name counts as documented and is
     * excluded from the candidates.
     *
     * The concrete probe URI can also be an instance of a different documented
     * template (`/members/me` alongside `/members/{member_id}`), and the
     * application would route the probe to that template's operation. Methods
     * documented by any colliding template are therefore excluded too; when
     * none survive, the path is skipped instead of reporting a failure the
     * spec does not contain.
     *
     * @param array<string, mixed> $pathItem
     * @param non-empty-list<array{ExploredOperation, array<string, mixed>}> $matching
     * @param list<ContractCheckSkip> $skips
     * @param array<string, array<string, mixed>> $paths every documented path item, unfiltered
     *
     * @return list<ContractCheckProbe>
     */
    private function buildUnsupportedMethodProbes(
        ContractCheck $check,
        string $path,
        array $pathItem,
        array $matching,
        int $derivedSeed,
        array &$skips,
        array $paths,
    ): array {
        // Every declared method name counts as documented: fixed fields under
        // their canonical uppercase key, additionalOperations entries verbatim.
        // OAS 3.2 forbids additionalOperations entries that spell a fixed
        // method ("PUT"), but the runtime resolver honors them case-sensitively,
        // so the probe must too — otherwise a documented method would be
        // reported as an unsupported-method contract failure.
        $documented = [];
        foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
            $documented[] = $declared['method'];
        }

        $candidates = [];
        foreach (HttpMethod::cases() as $method) {
            if (!in_array($method->value, $documented, true)) {
                $candidates[] = $method;
            }
        }
        if ($candidates === []) {
            $skips[] = new ContractCheckSkip(
                $check,
                $path,
                null,
                'Every explorable HTTP method is documented for this path; no undocumented method to probe.',
            );

            return [];
        }

        $lastReason = null;
        foreach ($matching as [$operation, $_rawOperation]) {
            if (HttpMethod::tryFrom($operation->method) === null) {
                $lastReason ??= sprintf(
                    'No documented operation with an explorer-supported method (%s) is available to generate concrete path parameters.',
                    HttpMethod::listOfValues(),
                );

                continue;
            }

            try {
                $cases = OpenApiEndpointExplorer::exploreUriOnly($this->specName, $operation->method, $operation->path, 1, $derivedSeed, $this->querySyntax);
            } catch (InvalidArgumentException $e) {
                $lastReason = $e->getMessage();

                continue;
            } catch (Throwable $e) {
                throw new RuntimeException($this->generationFailureMessage($check, $operation, $derivedSeed, $e), 0, $e);
            }

            foreach ($cases as $sourceCase) {
                $concretePath = $sourceCase->uri();
                $collisions = $this->collidingDocumentedMethods($concretePath, $paths, $candidates);

                $safeCandidates = array_values(array_filter(
                    $candidates,
                    static fn(HttpMethod $candidate): bool => !isset($collisions[$candidate->value]),
                ));
                if ($safeCandidates === []) {
                    $collisionDetails = [];
                    foreach ($candidates as $candidate) {
                        $collisionDetails[] = sprintf("%s is documented by '%s'", $candidate->value, $collisions[$candidate->value]);
                    }
                    $skips[] = new ContractCheckSkip($check, $path, null, sprintf(
                        "The concrete probe URI '%s' is also an instance of other documented path templates that declare every undocumented method for this path (%s); a probe would be routed to a documented operation and proves nothing.",
                        $concretePath,
                        implode(', ', $collisionDetails),
                    ));

                    return [];
                }

                return [new ContractCheckProbe(
                    $sourceCase->withMethod($safeCandidates[$derivedSeed % count($safeCandidates)]),
                    $operation,
                    // Path-level check: the probe's method has no documented
                    // operation by construction, so there is no operationId
                    // to name on a failure.
                    operationId: null,
                )];
            }
        }

        $skips[] = new ContractCheckSkip($check, $path, null, $lastReason ?? 'No documented operation could generate concrete path parameters.');

        return [];
    }

    /**
     * Candidate methods that a probe against `$concretePath` cannot disprove:
     * a candidate collides when a documented template also matches the
     * concrete URI and declares it. Candidates are undocumented on the probed
     * template by construction, so that template never appears in its
     * candidates' matchers and any match is a genuine collision. One matcher
     * per method keeps the scan at a handful of match calls per probe instead
     * of one per documented template.
     *
     * @param array<string, array<string, mixed>> $paths
     * @param non-empty-list<HttpMethod> $candidates
     *
     * @return array<string, string> candidate method name => colliding template declaring it
     */
    private function collidingDocumentedMethods(string $concretePath, array $paths, array $candidates): array
    {
        $collisions = [];
        foreach ($candidates as $candidate) {
            $template = $this->methodMatcher($candidate->value, $paths)?->match($concretePath);
            if ($template !== null) {
                $collisions[$candidate->value] = $template;
            }
        }

        return $collisions;
    }

    /** @param array<string, array<string, mixed>> $paths */
    private function methodMatcher(string $method, array $paths): ?OpenApiPathMatcher
    {
        if ($this->templatesByDocumentedMethod === null) {
            // Keyed by template to deduplicate a (spec-invalid but
            // runtime-honored) fixed field repeated under additionalOperations.
            $grouped = [];
            foreach ($paths as $template => $pathItem) {
                foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                    $grouped[$declared['method']][$template] = true;
                }
            }

            $this->templatesByDocumentedMethod = [];
            foreach ($grouped as $documentedMethod => $templates) {
                $this->templatesByDocumentedMethod[$documentedMethod] = array_keys($templates);
            }
        }

        if (!array_key_exists($method, $this->methodMatchers)) {
            $this->methodMatchers[$method] = $this->compileCollisionMatcher(
                $this->templatesByDocumentedMethod[$method] ?? [],
            );
        }

        return $this->methodMatchers[$method];
    }

    /** @param list<string> $templates */
    private function compileCollisionMatcher(array $templates): ?OpenApiPathMatcher
    {
        if ($templates === []) {
            return null;
        }

        try {
            return new OpenApiPathMatcher($templates);
        } catch (InvalidArgumentException) {
            // At least one template cannot compile (e.g. duplicate placeholder
            // names). Such a template cannot route a request, so it cannot
            // collide either; retry with the ones the matcher accepts.
        }

        $compilable = [];
        foreach ($templates as $template) {
            try {
                new OpenApiPathMatcher([$template]);
                $compilable[] = $template;
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $compilable === [] ? null : new OpenApiPathMatcher($compilable);
    }

    private function generationFailureMessage(
        ContractCheck $check,
        ExploredOperation $operation,
        int $derivedSeed,
        Throwable $failure,
    ): string {
        return sprintf(
            "Contract check input generation failed.\nCheck: %s\nSpec: %s\nOperation: %s\nMethod/path: %s %s\nGlobal seed: %d\nDerived seed: %d\nMessage: %s",
            $check->value,
            $this->specName,
            $operation->operationId ?? '(none)',
            $operation->method,
            $operation->path,
            $this->seed,
            $derivedSeed,
            $failure->getMessage(),
        );
    }

    /** @return array{int, mixed} the status and what the dispatcher returned */
    private function dispatchProbe(ContractCheck $check, ContractCheckProbe $probe, int $derivedSeed): array
    {
        $case = $probe->case;

        // Probes that exist to prove authentication is enforced must not be
        // handed credentials by the plan's own hook.
        return $this->runWithOperationHooks($probe->operation, $probe->authenticate, function () use ($check, $probe, $case, $derivedSeed): array {
            if ($probe->secondIdentity && $this->authenticateSecondIdentity !== null) {
                ($this->authenticateSecondIdentity)($probe->operation);
            }

            try {
                $response = $probe->conforming
                    ? ($this->dispatch)($case)
                    : RejectionProbe::during(fn(): mixed => ($this->dispatch)($case));

                return [self::statusOf($response), $response];
            } catch (Throwable $e) {
                throw new RuntimeException(sprintf(
                    "Contract check dispatch failed.\nCheck: %s\nSpec: %s\nMethod/path: %s %s\nGlobal seed: %d\nDerived seed: %d\nCurl: %s",
                    $check->value,
                    $this->specName,
                    $case->method->value,
                    $case->matchedPath,
                    $this->seed,
                    $derivedSeed,
                    $case->curlSnippet(),
                ), 0, $e);
            }
        });
    }
}
