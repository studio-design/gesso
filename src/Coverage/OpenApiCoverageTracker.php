<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use const E_USER_WARNING;
use const SORT_STRING;

use InvalidArgumentException;
use Studio\Gesso\Internal\SpecKeyedMap;
use Studio\Gesso\Internal\UnconstrainedSchema;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiPathItems;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Stubs\StubGenerator;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\MalformedSpecNode;

use function array_column;
use function array_is_list;
use function array_key_exists;
use function array_sum;
use function count;
use function explode;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function ksort;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function strcasecmp;
use function strcmp;
use function trigger_error;
use function trim;
use function usort;

/**
 * @phpstan-import-type SchemaBranchReport from SchemaBranchTracker
 *
 * @phpstan-type RecordedResponseCoverage array{
 *     state: ResponseCoverageState,
 *     hits: int,
 *     skipReason?: ?string,
 * }
 * @phpstan-type DeclaredResponse array{statusKey: string, contentTypeKey: string, unconstrained: bool}
 * @phpstan-type EndpointCoverage array{
 *     requestReached: bool,
 *     requestSkipReason: ?string,
 *     responses: array<string, RecordedResponseCoverage>,
 * }
 * @phpstan-type ResponseRow array{
 *     statusKey: string,
 *     contentTypeKey: string,
 *     state: ResponseCoverageState,
 *     hits: int,
 *     skipReason: ?string,
 *     unconstrained: bool,
 * }
 * @phpstan-type EndpointSummary array{
 *     endpoint: string,
 *     method: string,
 *     path: string,
 *     operationId: ?string,
 *     state: EndpointCoverageState,
 *     requestReached: bool,
 *     responses: list<ResponseRow>,
 *     coveredResponseCount: int,
 *     skippedResponseCount: int,
 *     unconstrainedResponseCount: int,
 *     totalResponseCount: int,
 *     unexpectedObservations: list<array{statusKey: string, contentTypeKey: string}>,
 *     attributeSkips: list<AttributeSkipEntry>,
 *     attributeSkippedRequestCount: int,
 * }
 * @phpstan-type AttributeSkipEntry array{reason: ?string, requests: int}
 * @phpstan-type AttributeSkipBucket array{operations: array<string, list<AttributeSkipEntry>>, unmatched: list<AttributeSkipEntry>}
 * @phpstan-type AttributeSkipRow array{operation: ?string, reason: ?string, requests: int}
 * @phpstan-type CoverageResult array{
 *     endpoints: list<EndpointSummary>,
 *     endpointTotal: int,
 *     endpointFullyCovered: int,
 *     endpointPartial: int,
 *     endpointUncovered: int,
 *     endpointRequestOnly: int,
 *     responseTotal: int,
 *     responseCovered: int,
 *     responseSkipped: int,
 *     responseUncovered: int,
 *     responseUnconstrained: int,
 *     unmatchedAttributeSkips: list<AttributeSkipEntry>,
 *     attributeSkippedRequests: int,
 *     schemaBranches?: SchemaBranchReport,
 * }
 * @phpstan-type CoverageStatePayload array{
 *     version: int,
 *     specs: array<string, array<string, array{
 *         requestReached: bool,
 *         requestSkipReason: ?string,
 *         responses: array<string, array{state: string, hits: int, skipReason: ?string}>,
 *     }>>,
 *     attributeSkips?: array<string, AttributeSkipBucket>,
 * }
 * @phpstan-type CoverageReportEntry array{
 *     label: string,
 *     renderer: callable(array<string, CoverageResult>): string,
 *     outputFile: ?string,
 * }
 */
final class OpenApiCoverageTracker
{
    /**
     * Wildcard sentinel for "any / no content-type" — used when a recording
     * predates content-type lookup (skipped responses) and when a spec
     * response has no `content` block.
     */
    public const ANY_CONTENT_TYPE = '*';

    /**
     * Format version stamped on every {@see self::exportState()} payload.
     * Bumped on incompatible structural changes; importers must reject
     * unknown versions to avoid misinterpreting future shapes.
     */
    public const STATE_FORMAT_VERSION = 1;

    /**
     * Service-locator slot for the static facade (Issue #229). The Laravel
     * `ValidatesOpenApiSchema` trait cannot receive a tracker via DI (traits
     * have no constructor), so the static methods route through whichever
     * instance the host installed via {@see self::setCurrent()}. PHPUnit's
     * extension wires this up at bootstrap; outside of a PHPUnit-managed run
     * the locator lazily mints a default instance on first access.
     */
    private static ?self $current = null;

    /**
     * Per-(spec, endpoint) coverage state. Endpoint key is `"{METHOD} {path}"`.
     *
     * Each (statusKey, contentTypeKey) pair is stored under
     * `"{statusKey}:{contentTypeKey}"` and tracks monotonic state — validated
     * > skipped, never demoted — so observation order across a suite does not
     * matter. `hits` increments on each recording. `skipReason` carries the
     * pattern that triggered the skip (latest recording wins).
     *
     * statusKey is the validator's matchedStatusCode (the literal HTTP status
     * for skipped, or the spec response key for validated/failed). Matching
     * against spec range keys (`5XX`, `default`) happens at compute time via
     * {@see self::statusKeyMatches()}.
     *
     * @var array<string, array<string, EndpointCoverage>>
     */
    private array $covered = [];

    /**
     * Issue #741: HTTP calls whose automatic validation `#[SkipOpenApi]`
     * suppressed, per spec, per operation key (or the unmatched bucket), as
     * a count per trimmed reason (`null` for none). Kept apart from
     * {@see self::$covered} so a skip is never a coverage observation.
     *
     * @var array<string, AttributeSkipBucket>
     */
    private array $attributeSkips = [];

    /** Imported states that carried no `attributeSkips` key (a pre-#741 writer). */
    private int $statesWithoutAttributeSkips = 0;

    public function __construct() {}

    /**
     * The "current" tracker instance — what the static facade methods
     * delegate to. The PHPUnit extension installs a fresh instance at
     * bootstrap so each test run starts clean; the lazy default exists for
     * unit tests and other host-less call sites that hit the static facade
     * before any setup ran.
     *
     * @internal The locator is a refactor seam for the static→instance
     *           migration in Issue #229. Production code should prefer the
     *           explicit instance API ({@see self::recordRequestOn()},
     *           {@see self::recordResponseOn()}, etc.); the facade exists
     *           only for call sites (the Laravel trait) that cannot receive
     *           DI.
     */
    public static function current(): self
    {
        return self::$current ??= new self();
    }

    /**
     * Install the "current" tracker instance. Called from the PHPUnit
     * extension's bootstrap so the suite-wide tracker is the one wired into
     * the subscriber. Drop the slot with {@see self::resetCurrent()} when
     * you want the next {@see self::current()} call to mint a fresh default.
     *
     * Triggers `E_USER_WARNING` when overwriting an installed instance that
     * already has recorded state — that pattern almost always means a test
     * forgot to call {@see self::resetCurrent()} before re-installing and
     * is about to silently drop observations. Matches the project's
     * existing "loud on suspicious state" style (see also
     * {@see self::warnMalformed()} and the v1-row rejection in
     * {@see StrictRequiredTracker::validateRow()}).
     *
     * @internal
     */
    public static function setCurrent(self $instance): void
    {
        if (self::$current !== null && self::$current->getCoveredOn() !== []) {
            trigger_error(
                '[OpenAPI Coverage] setCurrent() called while the previous '
                . 'instance still holds recorded coverage; observations on '
                . 'the outgoing instance will not contribute to reports. '
                . 'Call resetCurrent() first if this is intentional.',
                E_USER_WARNING,
            );
        }
        self::$current = $instance;
    }

    /**
     * Drop the installed instance so the next {@see self::current()} call
     * mints a fresh default. Symmetric with {@see self::setCurrent()};
     * splitting the two intents (install vs clear) keeps the type
     * signatures honest — `setCurrent(self)` is required-non-null, so
     * accidental `null` arguments are caught at compile time.
     *
     * @internal
     */
    public static function resetCurrent(): void
    {
        self::$current = null;
    }

    /**
     * Mark an endpoint as request-side reached. Used by request validators
     * which see a path/method but no response. Idempotent.
     *
     * `$skipReason`, when non-null, records that the request validator
     * downgraded a failure to Skipped because the response was a documented
     * 4xx (issue #179). Reconciliation mirrors response-side promotion:
     * a later "clean" recording (no reason) clears any prior reason — once
     * the same endpoint has been validated cleanly, subsequent skips do not
     * demote it.
     */
    public static function recordRequest(
        string $specName,
        string $method,
        string $path,
        ?string $skipReason = null,
    ): void {
        self::current()->recordRequestOn($specName, $method, $path, $skipReason);
    }

    /**
     * Record a response observation. `statusKey` is the spec key when the
     * validator matched a declared response (e.g. `"200"`), or the literal
     * HTTP status string when the response was skipped before lookup
     * (e.g. `"503"` matched the `5\d\d` skip pattern). `contentTypeKey` is
     * the spec media-type key (with the spec author's original casing) when
     * a content lookup happened, or null for skipped / 204 / non-JSON-only
     * responses — stored under {@see self::ANY_CONTENT_TYPE}.
     *
     * `validated` states win over `skipped` for the same (status, content)
     * pair across multiple recordings; `hits` accumulates.
     */
    public static function recordResponse(
        string $specName,
        string $method,
        string $path,
        string $statusKey,
        ?string $contentTypeKey,
        bool $schemaValidated,
        ?string $skipReason = null,
    ): void {
        self::current()->recordResponseOn(
            $specName,
            $method,
            $path,
            $statusKey,
            $contentTypeKey,
            $schemaValidated,
            $skipReason,
        );
    }

    /**
     * Record one HTTP call whose automatic validation `#[SkipOpenApi]`
     * suppressed (issue #741). A `null` method or path files it under the
     * spec's unmatched bucket.
     *
     * @internal Called by the Laravel trait; the report fields are the contract.
     */
    public static function recordAttributeSkip(string $specName, ?string $method, ?string $path, string $reason): void
    {
        self::current()->recordAttributeSkipOn($specName, $method, $path, $reason);
    }

    /**
     * Reset all recorded coverage to the empty state. Intended for test
     * isolation between runs.
     *
     * @internal
     */
    public static function reset(): void
    {
        self::current()->resetOn();
    }

    /**
     * Snapshot the current tracker state as a JSON-safe array. Used by the
     * paratest worker sidecar writer; the merge CLI reconstructs state via
     * {@see self::importState()}.
     *
     * Enums are serialized as their string `value`. The shape is otherwise
     * a 1:1 mirror of the internal {@see self::$covered} representation, so
     * round-tripping through JSON is lossless when no other writes occur.
     *
     * @internal Stable wire format for sidecar writers / merge CLI. The
     * `version` field gates compatibility — see {@see self::STATE_FORMAT_VERSION}.
     * Public users should not depend on the array shape.
     *
     * @return CoverageStatePayload
     */
    public static function exportState(): array
    {
        return self::current()->exportStateOn();
    }

    /**
     * Union-merge an exported state into the live tracker. Used by the
     * merge CLI to combine N paratest worker sidecars into a single report.
     *
     * Merge rules mirror the single-process {@see self::recordResponse()}
     * promotion semantics — the two paths share
     * {@see self::reconcileResponse()} so they cannot drift:
     *
     * - `requestReached` is OR-merged.
     * - For each `(statusKey, contentTypeKey)` pair, hits accumulate.
     * - `validated` wins over `skipped`. Once an existing entry is
     *   validated, an incoming `skipped` does not demote it.
     * - When both sides are `skipped`, the incoming `skipReason` wins
     *   when non-null (latest-record-wins).
     *
     * Validation is two-pass: the entire payload is parsed and rejected
     * up front before any state is mutated, so a malformed entry deep in
     * the payload cannot leave the tracker in a partially-merged state.
     *
     * @internal Companion to {@see self::exportState()}. Used by the merge CLI
     * and not part of the user-facing API.
     *
     * @param array<string, mixed> $state
     *
     * @throws InvalidArgumentException when the payload shape is unrecognised
     */
    public static function importState(array $state): void
    {
        self::current()->importStateOn($state);
    }

    /**
     * Diagnostic accessor: which `"METHOD path"` keys have any recorded
     * activity (request reached or any response observation), grouped by spec.
     * Intended for tests and CLI tooling that only need an "endpoint touched"
     * predicate; richer shape is available via {@see self::computeCoverage()}.
     *
     * @return array<string, array<string, true>>
     */
    public static function getCovered(): array
    {
        return self::current()->getCoveredOn();
    }

    /**
     * @return CoverageResult
     */
    public static function computeCoverage(string $specName): array
    {
        return self::current()->computeCoverageOn($specName);
    }

    /**
     * Instance counterpart of {@see self::recordRequest()} (Issue #229).
     */
    public function recordRequestOn(
        string $specName,
        string $method,
        string $path,
        ?string $skipReason = null,
    ): void {
        $key = self::endpointKey($method, $path);
        // Gate the reconciliation on `requestReached` rather than
        // `isset($covered[...])`. An entry can pre-exist purely because
        // `recordResponseOn()` initialised it (the trait orchestrator
        // currently runs request-before-response, but framework adapters
        // and the bulk-merge `importStateOn()` path can reach the tracker
        // in any order). Using $existed would treat such an entry as
        // "already cleanly request-validated" and silently drop the
        // skipReason on the first request-side recording — the very
        // mode this feature was added to surface.
        $wasRequestReached = $this->covered[$specName][$key]['requestReached'] ?? false;
        $this->covered[$specName][$key] ??= ['requestReached' => false, 'requestSkipReason' => null, 'responses' => []];
        $this->covered[$specName][$key]['requestReached'] = true;

        if (!$wasRequestReached) {
            // First request-side recording for this endpoint — store as-is.
            $this->covered[$specName][$key]['requestSkipReason'] = $skipReason;

            return;
        }

        $existingReason = $this->covered[$specName][$key]['requestSkipReason'];
        if ($skipReason === null) {
            // Clean recording promotes prior skipped state to validated.
            // Mirrors the response-side `Validated > Skipped` rule.
            $this->covered[$specName][$key]['requestSkipReason'] = null;
        } elseif ($existingReason !== null) {
            // skipped + skipped: latest non-null reason wins.
            $this->covered[$specName][$key]['requestSkipReason'] = $skipReason;
        }
        // else: existing is null (validated) and new has a reason — keep
        // null. Once an endpoint has been cleanly request-validated, a
        // later downgrade does not demote it.
    }

    /**
     * Instance counterpart of {@see self::recordResponse()} (Issue #229).
     *
     * Every call counts one observation. The tuple carries no exchange
     * identity, so the tracker never infers that a manual record refers to
     * an exchange a validator already recorded (issue #535 review): the
     * validators are the single recording site for validated exchanges, and
     * this method is for observations that never went through `validate()`.
     */
    public function recordResponseOn(
        string $specName,
        string $method,
        string $path,
        string $statusKey,
        ?string $contentTypeKey,
        bool $schemaValidated,
        ?string $skipReason = null,
    ): void {
        $endpointKey = self::endpointKey($method, $path);
        $contentKey = $contentTypeKey ?? self::ANY_CONTENT_TYPE;
        $responseKey = $statusKey . ':' . $contentKey;

        $this->covered[$specName][$endpointKey] ??= ['requestReached' => false, 'requestSkipReason' => null, 'responses' => []];
        $this->covered[$specName][$endpointKey]['responses'][$responseKey] = self::reconcileResponse(
            $this->covered[$specName][$endpointKey]['responses'][$responseKey] ?? null,
            $schemaValidated ? ResponseCoverageState::Validated : ResponseCoverageState::Skipped,
            1,
            $skipReason,
        );
    }

    /**
     * Instance counterpart of {@see self::reset()} (Issue #229). Direct
     * callers can also just drop the instance — there is no global state
     * to clear.
     */
    public function resetOn(): void
    {
        $this->covered = [];
        $this->attributeSkips = [];
        $this->statesWithoutAttributeSkips = 0;
    }

    /**
     * Instance counterpart of {@see self::recordAttributeSkip()}. The reason
     * is trimmed; an empty one is stored as `null`.
     *
     * @internal
     */
    public function recordAttributeSkipOn(string $specName, ?string $method, ?string $path, string $reason): void
    {
        $reason = trim($reason);
        $this->attributeSkips[$specName] ??= ['operations' => [], 'unmatched' => []];
        if ($method === null || $path === null) {
            self::addAttributeSkip($this->attributeSkips[$specName]['unmatched'], $reason === '' ? null : $reason, 1);

            return;
        }
        $key = self::endpointKey($method, $path);
        $this->attributeSkips[$specName]['operations'][$key] ??= [];
        self::addAttributeSkip($this->attributeSkips[$specName]['operations'][$key], $reason === '' ? null : $reason, 1);
    }

    /**
     * Every recorded `#[SkipOpenApi]` skip of a spec, straight from the
     * tracker: operations in key order, then the unmatched bucket
     * (`operation: null`). For runs where no validation ran, so no
     * {@see self::computeCoverageOn()} result carries them.
     *
     * @internal
     *
     * @return list<AttributeSkipRow>
     */
    public function attributeSkipRowsOn(string $specName): array
    {
        $bucket = $this->attributeSkips[$specName] ?? ['operations' => [], 'unmatched' => []];
        $operations = $bucket['operations'];
        ksort($operations, SORT_STRING);
        $rows = [];
        foreach ($operations as $operation => $entries) {
            foreach (self::sortAttributeSkips($entries) as $entry) {
                $rows[] = ['operation' => (string) $operation, 'reason' => $entry['reason'], 'requests' => $entry['requests']];
            }
        }
        foreach (self::sortAttributeSkips($bucket['unmatched']) as $entry) {
            $rows[] = ['operation' => null, 'reason' => $entry['reason'], 'requests' => $entry['requests']];
        }

        return $rows;
    }

    /**
     * How many imported states had no `attributeSkips` key, so the merged
     * skip counts are a lower bound.
     *
     * @internal
     */
    public function importedStatesWithoutAttributeSkips(): int
    {
        return $this->statesWithoutAttributeSkips;
    }

    /**
     * Instance counterpart of {@see self::exportState()} (Issue #229).
     *
     * @return CoverageStatePayload
     */
    public function exportStateOn(): array
    {
        $specs = [];
        foreach ($this->covered as $specName => $endpoints) {
            $specOut = [];
            foreach ($endpoints as $endpointKey => $entry) {
                $responses = [];
                foreach ($entry['responses'] as $responseKey => $row) {
                    $responses[$responseKey] = [
                        'state' => $row['state']->value,
                        'hits' => $row['hits'],
                        'skipReason' => $row['skipReason'] ?? null,
                    ];
                }
                $specOut[$endpointKey] = [
                    'requestReached' => $entry['requestReached'],
                    'requestSkipReason' => $entry['requestSkipReason'],
                    'responses' => $responses,
                ];
            }
            $specs[$specName] = $specOut;
        }

        $attributeSkips = [];
        foreach ($this->attributeSkips as $specName => $bucket) {
            $operations = [];
            foreach ($bucket['operations'] as $operation => $entries) {
                $operations[$operation] = self::sortAttributeSkips($entries);
            }
            $attributeSkips[$specName] = ['operations' => $operations, 'unmatched' => self::sortAttributeSkips($bucket['unmatched'])];
        }

        // Always written, also when empty, so the merge can tell "recorded
        // none" from "written by a pre-#741 worker".
        return ['version' => self::STATE_FORMAT_VERSION, 'specs' => $specs, 'attributeSkips' => $attributeSkips];
    }

    /**
     * Instance counterpart of {@see self::importState()} (Issue #229).
     *
     * @param array<string, mixed> $state
     *
     * @throws InvalidArgumentException when the payload shape is unrecognised
     */
    public function importStateOn(array $state): void
    {
        $normalised = self::validateStatePayload($state);
        $attributeSkips = array_key_exists('attributeSkips', $state)
            ? self::normaliseAttributeSkips($state['attributeSkips'])
            : null;

        // Both passes above validated everything; nothing was applied yet.
        if ($attributeSkips === null) {
            $this->statesWithoutAttributeSkips++;
        } else {
            foreach ($attributeSkips as $specName => $bucket) {
                $current = $this->attributeSkips[$specName] ?? ['operations' => [], 'unmatched' => []];
                foreach ($bucket['operations'] as $operation => $entries) {
                    $list = $current['operations'][$operation] ?? [];
                    foreach ($entries as $entry) {
                        self::addAttributeSkip($list, $entry['reason'], $entry['requests']);
                    }
                    $current['operations'][$operation] = $list;
                }
                $unmatched = $current['unmatched'];
                foreach ($bucket['unmatched'] as $entry) {
                    self::addAttributeSkip($unmatched, $entry['reason'], $entry['requests']);
                }
                $current['unmatched'] = $unmatched;
                $this->attributeSkips[$specName] = $current;
            }
        }
        foreach ($normalised as $specName => $endpoints) {
            foreach ($endpoints as $endpointKey => $entry) {
                // Same `wasRequestReached` gate as `recordRequestOn()` —
                // an entry that exists only because a prior `importStateOn`
                // or live `recordResponseOn` initialised it has no
                // request-side history; treat the incoming entry as
                // fresh from the request-side perspective so its
                // `requestSkipReason` is not silently dropped.
                $wasRequestReached = $this->covered[$specName][$endpointKey]['requestReached'] ?? false;
                $this->covered[$specName][$endpointKey] ??= ['requestReached' => false, 'requestSkipReason' => null, 'responses' => []];
                if ($entry['requestReached']) {
                    $this->covered[$specName][$endpointKey]['requestReached'] = true;
                }
                // Mirror the single-record recordRequestOn reconciliation so
                // sequential-record and bulk-merge paths cannot drift:
                //   - first request-side observation: store as-is
                //   - existing.validated wins over incoming.skipped
                //   - incoming.validated promotes existing.skipped to validated
                //   - skipped + skipped: latest non-null reason wins
                // Only entries whose incoming side actually carries a
                // request-side observation (`requestReached === true`)
                // participate in reconciliation — a response-only
                // incoming entry leaves the request-side state alone.
                $incomingReason = $entry['requestSkipReason'];
                if ($entry['requestReached']) {
                    if (!$wasRequestReached) {
                        $this->covered[$specName][$endpointKey]['requestSkipReason'] = $incomingReason;
                    } else {
                        $existingReason = $this->covered[$specName][$endpointKey]['requestSkipReason'];
                        if ($incomingReason === null) {
                            $this->covered[$specName][$endpointKey]['requestSkipReason'] = null;
                        } elseif ($existingReason !== null) {
                            $this->covered[$specName][$endpointKey]['requestSkipReason'] = $incomingReason;
                        }
                    }
                }
                foreach ($entry['responses'] as $responseKey => $row) {
                    $this->covered[$specName][$endpointKey]['responses'][$responseKey] = self::reconcileResponse(
                        $this->covered[$specName][$endpointKey]['responses'][$responseKey] ?? null,
                        $row['state'],
                        $row['hits'],
                        $row['skipReason'],
                    );
                }
            }
        }
    }

    /**
     * Returns true when any record (request or response) exists for the given
     * spec (Issue #229).
     */
    public function hasAnyCoverageOn(string $specName): bool
    {
        return ($this->covered[$specName] ?? []) !== [];
    }

    /**
     * Instance counterpart of {@see self::getCovered()} (Issue #229).
     *
     * @return array<string, array<string, true>>
     */
    public function getCoveredOn(): array
    {
        $external = [];

        foreach ($this->covered as $spec => $endpoints) {
            foreach ($endpoints as $endpointKey => $entry) {
                if ($entry['requestReached'] === false && $entry['responses'] === []) {
                    continue;
                }
                $external[$spec][$endpointKey] = true;
            }
        }

        return $external;
    }

    /**
     * Instance counterpart of {@see self::computeCoverage()} (Issue #229).
     *
     * @return CoverageResult
     */
    public function computeCoverageOn(string $specName): array
    {
        $spec = OpenApiSpecLoader::load($specName);
        $recordedEndpoints = $this->covered[$specName] ?? [];
        $endpoints = [];

        $endpointFullyCovered = 0;
        $endpointPartial = 0;
        $endpointUncovered = 0;
        $endpointRequestOnly = 0;
        $responseTotal = 0;
        $responseCovered = 0;
        $responseSkipped = 0;
        $responseUnconstrained = 0;

        $declaredEndpoints = self::collectDeclaredEndpoints($specName, $spec);
        $skipBucket = $this->attributeSkips[$specName] ?? ['operations' => [], 'unmatched' => []];
        // Skips under an operation key the live spec no longer declares fold
        // into the unmatched bucket below.
        $orphanSkips = $skipBucket['operations'];
        $attributeSkippedRequests = 0;

        foreach ($declaredEndpoints as $declared) {
            $endpointKey = $declared['endpoint'];
            $recorded = $recordedEndpoints[$endpointKey] ?? null;
            $rows = self::buildResponseRows($declared['responses'], $recorded['responses'] ?? []);
            $unexpected = self::collectUnexpectedObservations($declared['responses'], $recorded['responses'] ?? []);

            $coveredCount = 0;
            $skippedCount = 0;
            $unconstrainedCount = 0;
            foreach ($rows as $row) {
                if ($row['state'] === ResponseCoverageState::Validated) {
                    $coveredCount++;
                    if ($row['unconstrained']) {
                        $unconstrainedCount++;
                    }
                } elseif ($row['state'] === ResponseCoverageState::Skipped) {
                    $skippedCount++;
                }
            }
            $totalCount = count($rows);

            $requestReached = $recorded['requestReached'] ?? false;
            $hasAnyResponseObservation = ($recorded['responses'] ?? []) !== [];
            $state = self::deriveEndpointState(
                totalDeclared: $totalCount,
                covered: $coveredCount,
                skipped: $skippedCount,
                requestReached: $requestReached,
                hasAnyResponseObservation: $hasAnyResponseObservation,
            );

            match ($state) {
                EndpointCoverageState::AllCovered => $endpointFullyCovered++,
                EndpointCoverageState::Partial => $endpointPartial++,
                EndpointCoverageState::Uncovered => $endpointUncovered++,
                EndpointCoverageState::RequestOnly => $endpointRequestOnly++,
            };

            $responseTotal += $totalCount;
            $responseCovered += $coveredCount;
            $responseSkipped += $skippedCount;
            $responseUnconstrained += $unconstrainedCount;

            $attributeSkips = self::sortAttributeSkips($skipBucket['operations'][$endpointKey] ?? []);
            unset($orphanSkips[$endpointKey]);
            $attributeSkipCount = (int) array_sum(array_column($attributeSkips, 'requests'));
            $attributeSkippedRequests += $attributeSkipCount;

            $endpoints[] = [
                'endpoint' => $endpointKey,
                'method' => $declared['method'],
                'path' => $declared['path'],
                'operationId' => $declared['operationId'],
                'state' => $state,
                'requestReached' => $requestReached,
                'responses' => $rows,
                'coveredResponseCount' => $coveredCount,
                'skippedResponseCount' => $skippedCount,
                'unconstrainedResponseCount' => $unconstrainedCount,
                'totalResponseCount' => $totalCount,
                'unexpectedObservations' => $unexpected,
                'attributeSkips' => $attributeSkips,
                'attributeSkippedRequestCount' => $attributeSkipCount,
            ];
        }

        $unmatched = $skipBucket['unmatched'];
        foreach ($orphanSkips as $entries) {
            foreach ($entries as $entry) {
                self::addAttributeSkip($unmatched, $entry['reason'], $entry['requests']);
            }
        }
        $unmatched = self::sortAttributeSkips($unmatched);
        $attributeSkippedRequests += (int) array_sum(array_column($unmatched, 'requests'));

        return [
            'endpoints' => $endpoints,
            'endpointTotal' => count($endpoints),
            'endpointFullyCovered' => $endpointFullyCovered,
            'endpointPartial' => $endpointPartial,
            'endpointUncovered' => $endpointUncovered,
            'endpointRequestOnly' => $endpointRequestOnly,
            'responseTotal' => $responseTotal,
            'responseCovered' => $responseCovered,
            'responseSkipped' => $responseSkipped,
            'responseUncovered' => $responseTotal - $responseCovered - $responseSkipped,
            'responseUnconstrained' => $responseUnconstrained,
            'unmatchedAttributeSkips' => $unmatched,
            'attributeSkippedRequests' => $attributeSkippedRequests,
        ];
    }

    /**
     * Add `$requests` under `$reason`, matched by identity (`"0"` is a
     * reason, `null` is none) rather than used as an array key.
     *
     * @param list<AttributeSkipEntry> $entries
     */
    private static function addAttributeSkip(array &$entries, ?string $reason, int $requests): void
    {
        foreach ($entries as $i => $entry) {
            if ($entry['reason'] === $reason) {
                $entries[$i]['requests'] += $requests;

                return;
            }
        }
        $entries[] = ['reason' => $reason, 'requests' => $requests];
    }

    /**
     * By reason, `null` first, so worker split order cannot change output.
     *
     * @param list<AttributeSkipEntry> $entries
     *
     * @return list<AttributeSkipEntry>
     */
    private static function sortAttributeSkips(array $entries): array
    {
        usort($entries, static fn(array $a, array $b): int => match (true) {
            $a['reason'] === $b['reason'] => 0,
            $a['reason'] === null => -1,
            $b['reason'] === null => 1,
            default => strcmp($a['reason'], $b['reason']),
        });

        return $entries;
    }

    /**
     * Validate a present `attributeSkips` value; anything malformed throws
     * before the import mutates the tracker.
     *
     * @return array<string, AttributeSkipBucket>
     */
    private static function normaliseAttributeSkips(mixed $raw): array
    {
        $entries = SpecKeyedMap::entries($raw);
        if ($entries === null) {
            throw new InvalidArgumentException('invalid attributeSkips in coverage state payload: expected a map');
        }
        $out = [];
        foreach ($entries as [$specName, $bucket]) {
            if (!is_array($bucket)) {
                throw new InvalidArgumentException('invalid attributeSkips spec entry in coverage state payload');
            }
            // Only the outer key may be absent; a present bucket is complete.
            if (!array_key_exists('operations', $bucket) || !array_key_exists('unmatched', $bucket)) {
                throw new InvalidArgumentException('invalid attributeSkips spec entry in coverage state payload: expected both "operations" and "unmatched"');
            }
            $operations = $bucket['operations'];
            if (!is_array($operations)) {
                throw new InvalidArgumentException('invalid attributeSkips operations in coverage state payload');
            }
            $normalisedOperations = [];
            foreach ($operations as $operation => $entries) {
                if (!is_string($operation)) {
                    throw new InvalidArgumentException('invalid attributeSkips operation key in coverage state payload');
                }
                $normalisedOperations[$operation] = self::normaliseAttributeSkipEntries($entries);
            }
            $out[$specName] = [
                'operations' => $normalisedOperations,
                'unmatched' => self::normaliseAttributeSkipEntries($bucket['unmatched']),
            ];
        }

        return $out;
    }

    /**
     * @return list<AttributeSkipEntry>
     */
    private static function normaliseAttributeSkipEntries(mixed $entries): array
    {
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new InvalidArgumentException('invalid attributeSkips entry list in coverage state payload');
        }
        $out = [];
        foreach ($entries as $entry) {
            if (
                !is_array($entry) ||
                !array_key_exists('reason', $entry) ||
                ($entry['reason'] !== null && !is_string($entry['reason'])) ||
                !is_int($entry['requests'] ?? null) ||
                $entry['requests'] < 0
            ) {
                throw new InvalidArgumentException('invalid attributeSkips entry in coverage state payload: expected {reason: string|null, requests: int >= 0}');
            }
            $out[] = ['reason' => $entry['reason'], 'requests' => $entry['requests']];
        }

        return $out;
    }

    /**
     * Apply one (statusKey, contentTypeKey) observation onto an existing
     * recorded entry (or create a new one). The single source of truth for
     * the tracker's promotion semantics — shared between
     * {@see self::recordResponse()} (single-record path) and the bulk-merge
     * path used by {@see self::importState()} so the two cannot drift.
     *
     * Rules:
     * - new entry: store as-is, with `skipReason` cleared on Validated;
     * - hits accumulate;
     * - Validated wins over Skipped and clears `skipReason`;
     * - Skipped + Skipped: latest non-null `skipReason` wins.
     *
     * @param null|RecordedResponseCoverage $existing
     *
     * @return RecordedResponseCoverage
     */
    private static function reconcileResponse(
        ?array $existing,
        ResponseCoverageState $incomingState,
        int $incomingHits,
        ?string $incomingSkipReason,
    ): array {
        if ($existing === null) {
            return [
                'state' => $incomingState,
                'hits' => $incomingHits,
                'skipReason' => $incomingState === ResponseCoverageState::Validated ? null : $incomingSkipReason,
            ];
        }

        $existing['hits'] += $incomingHits;
        if ($incomingState === ResponseCoverageState::Validated) {
            // Promote skipped → validated; once validated, stay validated.
            $existing['state'] = ResponseCoverageState::Validated;
            $existing['skipReason'] = null;
        } elseif (
            $existing['state'] === ResponseCoverageState::Skipped &&
            $incomingState === ResponseCoverageState::Skipped &&
            $incomingSkipReason !== null
        ) {
            // Latest skipReason wins so the renderer surfaces the most recent
            // skip pattern. Typically all-the-same in practice but per-test
            // overrides should not be silently dropped.
            $existing['skipReason'] = $incomingSkipReason;
        }

        return $existing;
    }

    /**
     * Validate the payload structurally and resolve enums up-front. Returns
     * a normalised, fully-typed structure ready for direct application.
     * Throwing at any point leaves {@see self::$covered} untouched.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, array<string, array{
     *     requestReached: bool,
     *     requestSkipReason: ?string,
     *     responses: array<string, RecordedResponseCoverage>,
     * }>>
     */
    private static function validateStatePayload(array $state): array
    {
        if (!array_key_exists('version', $state)) {
            throw new InvalidArgumentException('coverage state payload is missing "version"');
        }
        if ($state['version'] !== self::STATE_FORMAT_VERSION) {
            throw new InvalidArgumentException(sprintf(
                'unsupported coverage state version: %s (expected %d)',
                is_int($state['version']) || is_string($state['version']) ? (string) $state['version'] : get_debug_type($state['version']),
                self::STATE_FORMAT_VERSION,
            ));
        }
        $specs = SpecKeyedMap::entries($state['specs'] ?? null);
        if ($specs === null) {
            throw new InvalidArgumentException('coverage state payload is missing "specs" map');
        }

        $normalised = [];
        foreach ($specs as [$specName, $endpoints]) {
            if (!is_array($endpoints)) {
                throw new InvalidArgumentException('invalid spec entry in coverage state payload');
            }
            $normalisedEndpoints = [];
            foreach ($endpoints as $endpointKey => $entry) {
                if (!is_string($endpointKey) || !is_array($entry)) {
                    throw new InvalidArgumentException('invalid endpoint entry in coverage state payload');
                }
                $normalisedEndpoints[$endpointKey] = self::normaliseEndpointEntry($entry);
            }
            $normalised[$specName] = $normalisedEndpoints;
        }

        return $normalised;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array{requestReached: bool, requestSkipReason: ?string, responses: array<string, RecordedResponseCoverage>}
     */
    private static function normaliseEndpointEntry(array $entry): array
    {
        $requestReached = isset($entry['requestReached']) && is_bool($entry['requestReached'])
            ? $entry['requestReached']
            : false;
        // `requestSkipReason` is optional in the wire format: paratest
        // sidecars written by older library versions (pre-#179) omit the
        // field, and a missing key normalises to null. Importer stays
        // backward-compatible with v1 payloads — no STATE_FORMAT_VERSION
        // bump is needed for the additive field. PRESENT-but-non-string
        // values (int, array, bool — i.e. real corruption) are rejected
        // loudly to match the response-side `state` strictness; silently
        // coercing them to null would mask a buggy serializer or
        // hand-edited sidecar as a clean "validated" recording.
        if (array_key_exists('requestSkipReason', $entry)) {
            $rawSkipReason = $entry['requestSkipReason'];
            if ($rawSkipReason !== null && !is_string($rawSkipReason)) {
                throw new InvalidArgumentException(sprintf(
                    'invalid requestSkipReason in coverage state payload: expected string|null, got %s',
                    get_debug_type($rawSkipReason),
                ));
            }
            $requestSkipReason = $rawSkipReason;
        } else {
            $requestSkipReason = null;
        }
        $responses = isset($entry['responses']) && is_array($entry['responses']) ? $entry['responses'] : [];

        $normalisedResponses = [];
        foreach ($responses as $responseKey => $row) {
            if (!is_string($responseKey) || !is_array($row)) {
                throw new InvalidArgumentException('invalid response entry in coverage state payload');
            }
            $stateRaw = $row['state'] ?? null;
            if (!is_string($stateRaw)) {
                throw new InvalidArgumentException('invalid response state in coverage state payload');
            }
            $state = ResponseCoverageState::tryFrom($stateRaw);
            if ($state === null) {
                throw new InvalidArgumentException(sprintf('invalid response state "%s" in coverage state payload', $stateRaw));
            }
            $normalisedResponses[$responseKey] = [
                'state' => $state,
                'hits' => isset($row['hits']) && is_int($row['hits']) ? $row['hits'] : 0,
                'skipReason' => isset($row['skipReason']) && is_string($row['skipReason']) ? $row['skipReason'] : null,
            ];
        }

        return [
            'requestReached' => $requestReached,
            'requestSkipReason' => $requestSkipReason,
            'responses' => $normalisedResponses,
        ];
    }

    private static function endpointKey(string $method, string $path): string
    {
        return OpenApiOperationResolver::normalizeMethodForKey($method) . ' ' . $path;
    }

    /**
     * Emit a PHPUnit-visible warning when the spec has structurally invalid
     * branches inside otherwise-valid `paths`. We don't throw — partial
     * coverage data is still useful — but staying silent would understate
     * totals without the user noticing.
     */
    private static function warnMalformed(string $specName, string $detail): void
    {
        trigger_error(
            sprintf("[OpenAPI Coverage] spec '%s': %s", $specName, $detail),
            E_USER_WARNING,
        );
    }

    /**
     * Walk the spec's `paths` map, root `webhooks`, and callback expressions
     * ({@see OpenApiPathItems::withPaths()}) and yield one entry per declared
     * (method, path) operation, listing all (statusKey, contentTypeKey)
     * pairs declared for it. A response with no `content` block contributes
     * a single `(statusKey, '*')` pair so 204-style responses appear in
     * coverage instead of being silently omitted.
     *
     * Malformed spec branches (a path mapped to a non-object, an operation
     * mapped to a non-object, or a response entry mapped to a non-object)
     * are skipped AND announced via E_USER_WARNING — silently dropping them
     * would understate `endpointTotal` / `responseTotal` and let the user
     * believe their spec was fully read. The eager `OpenApiSpecLoader::load()`
     * catches structural errors at bootstrap, but it permits the permissive
     * shapes (`responses: 200` as scalar) that this walker rejects.
     *
     * @param array<string, mixed> $spec
     *
     * @return list<array{
     *     endpoint: string,
     *     method: string,
     *     path: string,
     *     operationId: ?string,
     *     responses: list<DeclaredResponse>,
     * }>
     */
    private static function collectDeclaredEndpoints(string $specName, array $spec): array
    {
        // Webhook and callback operations are rows under their address.
        $pathItems = OpenApiSpecLoader::pathItems($specName);
        foreach ($pathItems->defects as $defect) {
            self::warnMalformed($specName, sprintf('%s is not an object (got %s); omitted from coverage', $defect['label'], MalformedSpecNode::describe($defect['node'])));
        }
        $declared = [];

        foreach ($pathItems->withPaths($spec) as $path => $methods) {
            $path = (string) $path;
            if (!is_array($methods)) {
                self::warnMalformed($specName, sprintf('path %s is not an object (got %s); omitted from coverage', (string) $path, get_debug_type($methods)));

                continue;
            }

            if (array_key_exists('additionalOperations', $methods) && MalformedSpecNode::isMalformed($methods['additionalOperations'])) {
                self::warnMalformed($specName, sprintf('path %s additionalOperations is not an object (got %s); omitted from coverage', (string) $path, MalformedSpecNode::describe($methods['additionalOperations'])));
            }

            foreach (OpenApiOperationResolver::declaredOperations($methods) as $declaredOperation) {
                $upper = $declaredOperation['method'];
                $operation = $declaredOperation['operation'];
                $isBaselineMethod = in_array($upper, StubGenerator::TRACKED_METHODS, true);
                $isAdditionalOperation = str_starts_with($declaredOperation['location'], 'additionalOperations[');
                if (!$isBaselineMethod && !$isAdditionalOperation) {
                    continue;
                }
                if (MalformedSpecNode::isMalformed($operation)) {
                    self::warnMalformed($specName, sprintf('operation %s %s (%s) is not an object (got %s); omitted from coverage', $upper, (string) $path, $declaredOperation['location'], MalformedSpecNode::describe($operation)));

                    continue;
                }

                $operationId = is_string($operation['operationId'] ?? null) ? $operation['operationId'] : null;
                $responses = is_array($operation['responses'] ?? null) ? $operation['responses'] : [];

                $responsePairs = [];
                foreach ($responses as $statusKey => $responseSpec) {
                    $statusKeyStr = (string) $statusKey;
                    // Specification extensions are legal on a Responses Object in
                    // 3.0/3.1/3.2 and are not responses. SpecResponseKeyResolver
                    // skips them at runtime, so counting them here would declare
                    // a tuple nothing can ever cover.
                    if (str_starts_with($statusKeyStr, 'x-')) {
                        continue;
                    }
                    if (!is_array($responseSpec)) {
                        self::warnMalformed($specName, sprintf('response %s %s %s is not an object (got %s); omitted from coverage', $upper, (string) $path, $statusKeyStr, get_debug_type($responseSpec)));

                        continue;
                    }
                    $content = is_array($responseSpec['content'] ?? null) ? $responseSpec['content'] : null;

                    if ($content === null || $content === []) {
                        $responsePairs[] = ['statusKey' => $statusKeyStr, 'contentTypeKey' => self::ANY_CONTENT_TYPE, 'unconstrained' => false];

                        continue;
                    }

                    foreach ($content as $contentTypeKey => $media) {
                        $responsePairs[] = [
                            'statusKey' => $statusKeyStr,
                            'contentTypeKey' => (string) $contentTypeKey,
                            'unconstrained' => UnconstrainedSchema::isUnconstrainedMediaType((string) $contentTypeKey, $media),
                        ];
                    }
                }

                $declared[] = [
                    'endpoint' => self::endpointKey($upper, $path),
                    'method' => $upper,
                    'path' => $path,
                    'operationId' => $operationId,
                    'responses' => $responsePairs,
                ];
            }
        }

        // Stable, predictable order: by endpoint key (method + path) so reports
        // are diff-friendly across runs.
        usort($declared, static fn(array $a, array $b): int => strcmp($a['endpoint'], $b['endpoint']));

        return $declared;
    }

    /**
     * For each declared (statusKey, contentTypeKey) pair on an endpoint,
     * compute the resolved state by reconciling against any recordings.
     * Validated wins over skipped; skipped wins over uncovered.
     *
     * Reconciliation pairs each recorded status to declared statuses via
     * exact match first, then via range matching (`5XX`/`5xx`/`default`).
     * Recorded `*` content matches any declared content-type; otherwise
     * matching is case-insensitive on the spec key.
     *
     * A row is unconstrained (issue #776) when its declared media type validates
     * against nothing AND a validated observation was recorded under exactly
     * (case-sensitively) this row's status and content-type keys. A `200` validation that only
     * reaches a `2XX` / `default` row through range matching, or a recording
     * without a content type, says nothing about this row's schema.
     *
     * @param list<DeclaredResponse> $declaredResponses
     * @param array<string, RecordedResponseCoverage> $recordedResponses
     *
     * @return list<ResponseRow>
     */
    private static function buildResponseRows(array $declaredResponses, array $recordedResponses): array
    {
        $rows = [];

        foreach ($declaredResponses as $declared) {
            $bestState = ResponseCoverageState::Uncovered;
            $hits = 0;
            $skipReason = null;
            $directlyValidated = false;

            foreach ($recordedResponses as $recordedKey => $entry) {
                [$recordedStatus, $recordedContent] = self::splitResponseKey($recordedKey);

                if (!self::statusKeyMatches($declared['statusKey'], $recordedStatus)) {
                    continue;
                }
                if (!self::contentTypeMatches($declared['contentTypeKey'], $recordedContent)) {
                    continue;
                }

                if ($entry['state'] === ResponseCoverageState::Validated) {
                    if ($bestState !== ResponseCoverageState::Validated) {
                        // Promotion from uncovered/skipped → drop any hits
                        // accumulated from skipped recordings so the
                        // displayed `hits` number reflects validations only.
                        $hits = $entry['hits'];
                    } else {
                        $hits += $entry['hits'];
                    }
                    $bestState = ResponseCoverageState::Validated;
                    $skipReason = null;
                    // Exact, unlike the matching above: the validator records the
                    // spec keys it selected verbatim, so `application/json` and
                    // `Application/JSON` declared side by side stay apart.
                    $directlyValidated = $directlyValidated || (
                        $declared['statusKey'] === $recordedStatus &&
                        $declared['contentTypeKey'] === $recordedContent
                    );

                    continue;
                }

                if ($bestState === ResponseCoverageState::Uncovered) {
                    $bestState = ResponseCoverageState::Skipped;
                    $hits = $entry['hits'];
                    $skipReason = $entry['skipReason'] ?? null;

                    continue;
                }
                if ($bestState === ResponseCoverageState::Skipped) {
                    $hits += $entry['hits'];
                    if (($entry['skipReason'] ?? null) !== null) {
                        $skipReason = $entry['skipReason'];
                    }
                }
            }

            $rows[] = [
                'statusKey' => $declared['statusKey'],
                'contentTypeKey' => $declared['contentTypeKey'],
                'state' => $bestState,
                'hits' => $hits,
                'skipReason' => $skipReason,
                'unconstrained' => $declared['unconstrained'] && $directlyValidated,
            ];
        }

        // Sort within an endpoint: statusKey ascending, contentTypeKey ascending,
        // with `*` last so concrete content-types stay grouped.
        usort($rows, static function (array $a, array $b): int {
            $statusCmp = strcmp($a['statusKey'], $b['statusKey']);
            if ($statusCmp !== 0) {
                return $statusCmp;
            }
            if ($a['contentTypeKey'] === self::ANY_CONTENT_TYPE && $b['contentTypeKey'] !== self::ANY_CONTENT_TYPE) {
                return 1;
            }
            if ($b['contentTypeKey'] === self::ANY_CONTENT_TYPE && $a['contentTypeKey'] !== self::ANY_CONTENT_TYPE) {
                return -1;
            }

            return strcasecmp($a['contentTypeKey'], $b['contentTypeKey']);
        });

        return $rows;
    }

    /**
     * Recorded entries that don't reconcile to any spec declaration are
     * surfaced separately so a test exercising an undocumented response
     * (e.g. real `503` against a spec with no `5XX` declaration) is visible
     * without inflating "uncovered" counts.
     *
     * @param list<DeclaredResponse> $declaredResponses
     * @param array<string, RecordedResponseCoverage> $recordedResponses
     *
     * @return list<array{statusKey: string, contentTypeKey: string}>
     */
    private static function collectUnexpectedObservations(array $declaredResponses, array $recordedResponses): array
    {
        $unexpected = [];

        foreach ($recordedResponses as $recordedKey => $_entry) {
            [$recordedStatus, $recordedContent] = self::splitResponseKey($recordedKey);

            $matched = false;
            foreach ($declaredResponses as $declared) {
                if (
                    self::statusKeyMatches($declared['statusKey'], $recordedStatus) &&
                    self::contentTypeMatches($declared['contentTypeKey'], $recordedContent)
                ) {
                    $matched = true;

                    break;
                }
            }

            if (!$matched) {
                $unexpected[] = ['statusKey' => $recordedStatus, 'contentTypeKey' => $recordedContent];
            }
        }

        // Stable order for diff-friendly output.
        usort($unexpected, static function (array $a, array $b): int {
            $cmp = strcmp($a['statusKey'], $b['statusKey']);

            return $cmp !== 0 ? $cmp : strcasecmp($a['contentTypeKey'], $b['contentTypeKey']);
        });

        return $unexpected;
    }

    /**
     * Determine the endpoint-level state from declared / covered / skipped
     * counts. `request-only` covers two situations: (a) no responses are
     * declared in spec and the request hook fired ("auto-validate-request
     * without auto-assert"), and (b) responses ARE declared but every
     * observation reconciled only to `unexpectedObservations` so the
     * declared coverage is empty — without this carve-out the endpoint
     * would read `uncovered` despite test traffic.
     */
    private static function deriveEndpointState(
        int $totalDeclared,
        int $covered,
        int $skipped,
        bool $requestReached,
        bool $hasAnyResponseObservation,
    ): EndpointCoverageState {
        if ($totalDeclared === 0) {
            // No response definitions in spec — this happens for operations
            // declared without a `responses` block. Treat as request-only when
            // the endpoint was reached (request hook fired) so it's not lost.
            return $requestReached || $hasAnyResponseObservation
                ? EndpointCoverageState::RequestOnly
                : EndpointCoverageState::Uncovered;
        }

        if ($covered === 0 && $skipped === 0) {
            return $requestReached || $hasAnyResponseObservation
                ? EndpointCoverageState::RequestOnly
                : EndpointCoverageState::Uncovered;
        }

        if ($covered === $totalDeclared) {
            return EndpointCoverageState::AllCovered;
        }

        return EndpointCoverageState::Partial;
    }

    /**
     * Spec key matches recorded key when:
     * - exact case-insensitive match
     * - `default` matches anything (asymmetric — only when `$specKey === 'default'`,
     *   never when the recording is `'default'`)
     * - `1XX`/`2XX`/`3XX`/`4XX`/`5XX` (case-insensitive) matches a literal
     *   3-digit status whose first digit equals the leading digit. Range
     *   matching is **symmetric**: spec=`5XX` vs recorded=`503` and the
     *   reverse both succeed. The validator currently records literal statuses
     *   so the reverse-direction branch supports tests and framework-agnostic
     *   external callers that may pass range keys directly to `recordResponse()`.
     */
    private static function statusKeyMatches(string $specKey, string $recordedKey): bool
    {
        if (strcasecmp($specKey, $recordedKey) === 0) {
            return true;
        }

        if (strcasecmp($specKey, 'default') === 0) {
            return true;
        }

        // Range key on the spec side: e.g. spec="5XX" recorded="503".
        if (preg_match('/^([1-5])[xX]{2}$/', $specKey, $matches) === 1 &&
            preg_match('/^[1-5][0-9]{2}$/', $recordedKey) === 1 &&
            $recordedKey[0] === $matches[1]
        ) {
            return true;
        }

        // Range key on the recorded side is unusual (validators record literal
        // statuses) but support symmetry for tests/external callers.
        if (preg_match('/^([1-5])[xX]{2}$/', $recordedKey, $matches) === 1 &&
            preg_match('/^[1-5][0-9]{2}$/', $specKey) === 1 &&
            $specKey[0] === $matches[1]
        ) {
            return true;
        }

        return false;
    }

    /**
     * `*` (the wildcard sentinel) on either side matches anything; otherwise
     * comparison is case-insensitive against the spec author's literal key.
     */
    private static function contentTypeMatches(string $specContentType, string $recordedContentType): bool
    {
        if ($specContentType === self::ANY_CONTENT_TYPE || $recordedContentType === self::ANY_CONTENT_TYPE) {
            return true;
        }

        return strcasecmp($specContentType, $recordedContentType) === 0;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function splitResponseKey(string $key): array
    {
        $parts = explode(':', $key, 2);

        return [$parts[0], $parts[1] ?? self::ANY_CONTENT_TYPE];
    }
}
