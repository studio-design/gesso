<?php

declare(strict_types=1);

namespace Studio\Gesso\PHPUnit;

use Closure;
use InvalidArgumentException;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use RuntimeException;
use Studio\Gesso\Baseline\BaselineGrowth;
use Studio\Gesso\Baseline\BaselineStaleMode;
use Studio\Gesso\Baseline\CoverageBaseline;
use Studio\Gesso\Baseline\CoverageBaselineEvaluator;
use Studio\Gesso\Baseline\CoverageBaselineFile;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\CoverageSidecarReader;
use Studio\Gesso\Coverage\CoverageSidecarWriter;
use Studio\Gesso\Coverage\CoverageThresholdEvaluator;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageReportBuilder;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Coverage\StrictFindings;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\Internal\CoverageReportWriter;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\PartialRunDecision;
use Studio\Gesso\Internal\SpecDigest;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesAsserter;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesMode;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesReport;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredAsserter;
use Studio\Gesso\Validation\Strict\StrictRequiredMode;
use Studio\Gesso\Validation\Strict\StrictRequiredPerCallChecker;
use Studio\Gesso\Validation\Strict\StrictRequiredReport;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function count;
use function function_exists;
use function getenv;
use function glob;
use function implode;
use function is_array;
use function is_dir;
use function is_string;
use function posix_getppid;
use function register_shutdown_function;
use function rmdir;
use function sprintf;
use function trim;
use function unlink;

/**
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final readonly class CoverageReportSubscriber implements ExecutionFinishedSubscriber
{
    private OpenApiCoverageTracker $coverageTracker;
    private StrictAdditionalPropertiesTracker $strictAdditionalPropertiesTracker;
    private StrictRequiredTracker $strictRequiredTracker;
    private SdkExerciseCoverageTracker $sdkExerciseCoverageTracker;
    private SchemaBranchTracker $schemaBranchTracker;
    private TestIndexTracker $testIndexTracker;

    /** @var null|array<string, mixed> */
    private ?array $loaderConfiguration;

    /**
     * @param string[] $specs
     * @param null|OpenApiCoverageTracker $coverageTracker Production callers (the PHPUnit extension) pass the
     *                                                     run-level instance they own. Passing `null` resolves
     *                                                     once at construction via {@see OpenApiCoverageTracker::current()},
     *                                                     so the field remains non-null after the ctor and the
     *                                                     `readonly` invariant holds end-to-end.
     * @param null|StrictRequiredTracker $strictRequiredTracker Same shape as $coverageTracker.
     * @param null|Closure(string): void $stderrWriter Optional sink for warnings (stale/invalid specs,
     *                                                 failed file_put_contents). Falls back to {@see Diagnostics::stderr()} when
     *                                                 null. Injected for testability.
     * @param null|string $sidecarDir Directory the worker-mode branch will drop its JSON sidecar into. When
     *                                {@see self::resolveWorkerToken()} finds a token — `TEST_TOKEN` from paratest,
     *                                or `GESSO_SIDECAR_TOKEN` naming a CI shard — the subscriber short-circuits
     *                                rendering and writes the tracker state here for the merge CLI to pick up.
     *                                `null` falls back to a default under `sys_get_temp_dir()`.
     * @param null|float $minEndpointCoverage Optional gate: when not null and `endpointFullyCovered/endpointTotal`
     *                                        (rolled across `$specs`) is below this percent, the subscriber prints
     *                                        a FAIL/WARN line. See issue #135.
     * @param null|float $minResponseCoverage Same idea, but at `(method, path, status, content-type)` granularity.
     * @param null|float $minSdkExerciseCoverage Gate SDK decoder exercise at eligible response-schema granularity.
     * @param null|float $minConstrainedResponseCoverage Issue #856: gate the share of validated responses whose
     *                                                   schema is not unconstrained (`100` = none unconstrained).
     * @param bool $minCoverageStrict Treat threshold misses as exit non-zero (the default); false only warns.
     * @param null|Closure(int): void $exitHandler Test seam for the strict-miss exit. Defaults to `exit(1)`
     *                                             deferred to shutdown, after PHPUnit has finished.
     * @param null|string $baselineGeneratePath Issue #402: destination of a violation-baseline generation run
     *                                          (`GESSO_BASELINE_GENERATE`). When non-null the subscriber writes the
     *                                          collected fingerprints here at run end; partial runs refuse the write
     *                                          (an incomplete baseline would hide violations). Worker mode instead
     *                                          stages the fingerprints in the sidecar envelope for
     *                                          `gesso coverage:merge --baseline="violations=…"` to union (issue #417).
     * @param null|TestRunCompletionTracer $baselineCompletionTracer Issue #402: registered by the extension for
     *                                                               enforcement runs. Unless it can prove every
     *                                                               planned test finished with no defects, stale
     *                                                               evaluation is skipped — an unhit baseline entry
     *                                                               proves nothing if later assertions never ran.
     * @param null|PartialRunDecision $partialRun Issue #221: when non-null (the run is partial), the subscriber
     *                                            skips every persistent file write (output_file, junit_output,
     *                                            json_output, html_output, GITHUB_STEP_SUMMARY) and emits one
     *                                            stderr WARNING listing the skipped targets. Issue #438: the
     *                                            threshold gate is skipped too (with a one-line NOTE) — a subset
     *                                            cannot prove a suite-wide coverage rate, so evaluating it would
     *                                            fail every suite-selecting CI shard. Console rendering is
     *                                            unaffected — it reads in-memory state and is transient. `null`
     *                                            (the backwards-compat default) means full-run behavior.
     * @param null|CoverageBaseline $coverageBaseline Issue #481: the committed set of known-uncovered responses,
     *                                                loaded and validated by the extension. Non-null puts the run in
     *                                                coverage-baseline enforcement — an uncovered response missing
     *                                                from the set fails the run by name, independent of any
     *                                                percentage.
     * @param null|string $coverageBaselineGeneratePath Issue #481: destination of a coverage-baseline generation run
     *                                                  (`GESSO_BASELINE_GENERATE`, shared with the violation
     *                                                  baseline). Mutually exclusive with $coverageBaseline.
     * @param BaselineStaleMode $coverageBaselineStaleMode Issue #481: how entries that are covered now — the
     *                                                     ratchet-down signal — are reported.
     * @param null|PartialRunDecision $namedShardPartialRun Issue #740: $partialRun without the `--testsuite` /
     *                                                      `--exclude-testsuite` signals — what a named shard
     *                                                      (`GESSO_SIDECAR_TOKEN`) reports as partial when it stages
     *                                                      violation-baseline hits for the merge.
     * @param bool $phpunitPrintsJson Issue #890: PHPUnit writes its result as JSON to stdout (`--json`, PHPUnit
     *                                13.5+). The console report goes to STDERR.
     * @param bool $specDigest Issue #1014: record which spec the run validated against, for
     *                         `coverage:gate --require-spec-digest`.
     * @param null|string $childSidecarDir Issue #865: where process-isolated tests' child processes (PHPUnit 13.4+)
     *                                     leave their observations; folded in before anything else at run end.
     */
    public function __construct(
        private array $specs,
        private ?string $outputFile,
        private ConsoleOutput $consoleOutput,
        private ?string $githubSummaryPath,
        ?OpenApiCoverageTracker $coverageTracker = null,
        ?StrictRequiredTracker $strictRequiredTracker = null,
        private ?Closure $stderrWriter = null,
        private ?string $sidecarDir = null,
        private ?float $minEndpointCoverage = null,
        private ?float $minResponseCoverage = null,
        private ?float $minSdkExerciseCoverage = null,
        private bool $minCoverageStrict = true,
        private ?Closure $exitHandler = null,
        private ?string $junitOutput = null,
        private ?string $jsonOutput = null,
        private ?string $htmlOutput = null,
        private ?PartialRunDecision $partialRun = null,
        private StrictRequiredMode $strictRequiredMode = StrictRequiredMode::Off,
        private ?string $baselineGeneratePath = null,
        private BaselineStaleMode $baselineStaleMode = BaselineStaleMode::Note,
        private ?TestRunCompletionTracer $baselineCompletionTracer = null,
        ?StrictAdditionalPropertiesTracker $strictAdditionalPropertiesTracker = null,
        private StrictAdditionalPropertiesMode $strictAdditionalPropertiesMode = StrictAdditionalPropertiesMode::Off,
        ?SdkExerciseCoverageTracker $sdkExerciseCoverageTracker = null,
        private ?CoverageBaseline $coverageBaseline = null,
        private ?string $coverageBaselineGeneratePath = null,
        private BaselineStaleMode $coverageBaselineStaleMode = BaselineStaleMode::Note,
        private ?PartialRunDecision $namedShardPartialRun = null,
        ?SchemaBranchTracker $schemaBranchTracker = null,
        private bool $phpunitPrintsJson = false,
        private ?float $minConstrainedResponseCoverage = null,
        private bool $specDigest = false,
        private ?string $childSidecarDir = null,
        ?TestIndexTracker $testIndexTracker = null,
    ) {
        // Eager resolution at construction time keeps the readonly invariant
        // honest: by the time any other method runs, $coverageTracker and
        // $strictRequiredTracker are guaranteed non-null and pinned. Tests
        // can still pass `null` (or omit the args) and inherit whatever the
        // process-global locator was wired with at the call site, but the
        // subscriber's runtime view does not flip-flop between an injected
        // ref and a live `current()` lookup.
        $this->coverageTracker = $coverageTracker ?? OpenApiCoverageTracker::current();
        $this->strictRequiredTracker = $strictRequiredTracker ?? StrictRequiredTracker::current();
        $this->strictAdditionalPropertiesTracker = $strictAdditionalPropertiesTracker ?? StrictAdditionalPropertiesTracker::current();
        $this->sdkExerciseCoverageTracker = $sdkExerciseCoverageTracker ?? SdkExerciseCoverageTracker::current();
        $this->schemaBranchTracker = $schemaBranchTracker ?? SchemaBranchTracker::current();
        $this->testIndexTracker = $testIndexTracker ?? TestIndexTracker::current();

        $this->loaderConfiguration = OpenApiSpecLoader::exportConfiguration();
    }

    /**
     * Resolve the token that puts this process into sidecar-only mode, or
     * `null` for the normal in-process rendering path.
     *
     * Two sources, in priority order:
     *
     *  - `GESSO_SIDECAR_TOKEN` (issue #434): the explicit opt-in for any
     *    process. Sharding a suite across CI *jobs* produces the same "N
     *    processes each hold a slice" situation paratest produces, but
     *    nothing in the environment says so — so the user names the shard
     *    and that name is both the request to export and the sidecar's
     *    identity. One knob: an export mode with no name could not produce
     *    distinct filenames across runners, and a name with no export mode
     *    would do nothing. It wins over `TEST_TOKEN` so a sharded job that
     *    *also* runs paratest namespaces its sidecars by shard; the pid in
     *    the filename keeps that job's workers apart.
     *  - `TEST_TOKEN`: set by paratest in every worker process (currently a
     *    1..N slot index) and unset for sequential PHPUnit runs. Runners
     *    that wrap paratest (e.g. Pest `--parallel`) inherit it, so no
     *    per-runner detection is needed.
     */
    public static function resolveWorkerToken(): ?string
    {
        foreach (['GESSO_SIDECAR_TOKEN', 'TEST_TOKEN'] as $name) {
            $token = getenv($name);
            if ($token !== false && trim($token) !== '') {
                return $token;
            }
        }

        return null;
    }

    /** @phpcsSuppress SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter */
    public function notify(ExecutionFinished $event): void
    {
        try {
            $this->finishRun();
        } catch (DeferredGateExit) {
            // A gate failed; the exit waits for shutdown.
        }
    }

    /**
     * Issue #596: the run this worker's sidecar belongs to, so the merge can
     * ignore leftovers from an earlier run. Precedence:
     *  - `GESSO_RUN_ID`: explicit, for CI.
     *  - `GESSO_SIDECAR_TOKEN` set: `null`. Shards run on separate machines,
     *    so only an explicit id can tie them together; a per-machine id would
     *    split them.
     *  - otherwise (a paratest worker) the parent pid: every worker is a
     *    direct child of the one master, so its pid names the run. `null`
     *    without ext-posix.
     */
    private static function resolveRunId(): ?string
    {
        $explicit = getenv('GESSO_RUN_ID');
        if ($explicit !== false && trim($explicit) !== '') {
            return CoverageSidecarWriter::sanitise(trim($explicit));
        }
        $shard = getenv('GESSO_SIDECAR_TOKEN');
        if (($shard !== false && trim($shard) !== '') || !function_exists('posix_getppid')) {
            return null;
        }

        return (string) posix_getppid();
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private static function childHalf(array $payload, string $half): array
    {
        if (!is_array($payload[$half])) {
            throw new InvalidArgumentException(sprintf('Child sidecar "%s" must be an array.', $half));
        }

        return $payload[$half];
    }

    private function finishRun(): void
    {
        $this->importChildSidecars();

        $workerToken = self::resolveWorkerToken();
        if ($workerToken !== null) {
            $this->writeWorkerSidecar($workerToken, self::resolveRunId());

            // Free cached spec data; the merge CLI re-loads on its own.
            OpenApiSpecLoader::clearCache();

            return;
        }

        $this->restoreSpecLoaderConfigurationIfReset();

        // Written before the gates below because `strict_*` in fail mode can
        // terminate the process; the residual count is the migration signal for
        // the next major and must not depend on the run passing.
        $this->reportDeprecations();

        $results = $this->computeAllResults();
        // Issue #741: when every HTTP call was skipped by #[SkipOpenApi], the
        // reports still list the skips. Only rendering reads these; every
        // gate below keeps reading $results.
        $reportResults = $results === []
            ? $this->reportWriter()->computeResults($this->specs, $this->coverageTracker, forReports: true)
            : $results;
        $sdkResults = $this->computeAllSdkResults();
        // Issue #742: the opt-in schema-branch block rides on the rendered
        // results; the SDK copy only reaches the JSON report of a spec with
        // no HTTP result.
        if ($this->schemaBranchTracker->isRecording()) {
            $reportResults = $this->schemaBranchTracker->attachTo($reportResults, 0);
            $sdkResults = $this->schemaBranchTracker->attachToSdk($sdkResults, $reportResults, 0);
        }
        // Issue #1014: only the JSON report carries the digest. The specs
        // are still cached from computing the results above. Like the
        // schema-branch block, a spec with no HTTP result carries it on its
        // SDK result.
        if ($this->specDigest && $this->jsonOutput !== null && $this->partialRun === null) {
            $block = static function (string $spec): array {
                $digest = SpecDigest::forLoaded($spec);

                return $digest === null ? SpecDigest::block([], 1) : SpecDigest::block([$digest], 0);
            };
            foreach ($reportResults as $spec => $result) {
                $result['specDigest'] = $block((string) $spec);
                $reportResults[$spec] = $result;
            }
            foreach ($sdkResults as $spec => $result) {
                if (!isset($reportResults[$spec])) {
                    $result['specDigest'] = $block((string) $spec);
                    $sdkResults[$spec] = $result;
                }
            }
        }

        // Issue #783: one strict walk feeds both the JSON report and the gates.
        $strictRequiredAnalysis = $this->strictRequiredMode !== StrictRequiredMode::Off && $this->partialRun === null
            ? StrictRequiredAsserter::analyse($this->strictRequiredMode, $this->strictRequiredTracker)
            : null;
        $strictAdditionalPropertiesReports = $this->strictAdditionalPropertiesMode !== StrictAdditionalPropertiesMode::Off
            ? StrictAdditionalPropertiesAsserter::detectAll($this->strictAdditionalPropertiesTracker)
            : null;
        // With nothing observed the check did not evaluate the run, so the
        // report says nothing rather than "no findings".
        [$reportResults, $sdkResults] = StrictFindings::attach(
            $reportResults,
            $sdkResults,
            $this->strictRequiredTracker->recordedSpecsOn() === [] ? null : $strictRequiredAnalysis['reports'] ?? null,
            $this->strictAdditionalPropertiesTracker->evaluationsOn() === 0 ? null : $strictAdditionalPropertiesReports,
        );

        // Issue #1015: the opt-in test index rides the same way.
        if ($this->testIndexTracker->isRecording()) {
            $reportResults = $this->testIndexTracker->attachTo($reportResults, 0);
            $sdkResults = $this->testIndexTracker->attachToSdk($sdkResults, $reportResults, 0);
        }

        // Free cached spec data now that coverage has been computed. The
        // strict-required gate reads the specs again, so when it will run
        // the clear waits for it instead of making it load them twice.
        if ($this->strictRequiredMode === StrictRequiredMode::Off || $this->partialRun !== null) {
            OpenApiSpecLoader::clearCache();
        }

        if ($results === [] && $sdkResults === []) {
            // No report is rendered here, so skips are listed on STDERR.
            $this->reportAttributeSkipsWithoutResults();
            // C2: a strict CI gate must not silently pass when zero contract
            // assertions ran. Pre-fix, this branch quietly returned 0 even
            // though the user had opted into fail-fast via min_*_coverage.
            $this->failOnEmptyResultsIfGated();
            $this->writeBaselineFile();
            $this->reportBaselineEnforcement();
            $this->handleCoverageBaseline($results);
            $this->evaluateStrictRequiredGate($strictRequiredAnalysis);
            $this->evaluateStrictAdditionalPropertiesGate($strictAdditionalPropertiesReports);
            OpenApiSpecLoader::clearCache();

            return;
        }

        $showSdk = CoverageReportWriter::showsSdkExercise($results, $sdkResults, $this->minSdkExerciseCoverage !== null);
        // PHPUnit's progress line has no trailing newline; the other modes open with their own.
        $report = ($this->consoleOutput === ConsoleOutput::SUMMARY ? "\n\n" : '')
            . ConsoleCoverageRenderer::render($reportResults, $this->consoleOutput, $showSdk ? $sdkResults : [], $this->thresholdGateStatus($results, $sdkResults), $this->baselineHits());
        if ($this->phpunitPrintsJson) {
            // Issue #890: stdout carries only PHPUnit's JSON document.
            $this->writeStderr($report);
        } else {
            echo $report;
        }

        $this->writeReports($reportResults, $sdkResults, $showSdk);

        $this->writeBaselineFile();

        $this->reportBaselineEnforcement();

        if ($results === [] && $this->hasHttpThreshold()) {
            $this->failOnEmptyResultsIfGated(httpOnly: true);
            if (!$this->minCoverageStrict && $this->partialRun === null) {
                $this->evaluateThresholdGate($results, $sdkResults, includeHttp: false);
            }
        } else {
            $this->evaluateThresholdGate($results, $sdkResults);
        }

        $this->handleCoverageBaseline($results);

        // Issue #224: schema under-description detection runs after coverage
        // rendering so a strict-mode fail does not suppress the coverage
        // report users rely on for triaging the failure.
        $this->evaluateStrictRequiredGate($strictRequiredAnalysis);
        $this->evaluateStrictAdditionalPropertiesGate($strictAdditionalPropertiesReports);
        OpenApiSpecLoader::clearCache();
    }

    /**
     * Run the strict_required asserter against the tracker state and route
     * the message to stderr + GitHub Step Summary. `Fail` mode terminates
     * the process so paratest CI surfaces the non-zero exit; `Warn` mode
     * leaves the run successful but prints the diagnostic block.
     *
     * Off mode, "no drift", partial-run, and unresolved-only short-circuit
     * cleanly so this method is safe to invoke unconditionally from the
     * sequential branch.
     *
     * `$analysis` is null when the mode is off or the run is partial.
     *
     * @param null|array{reports: list<StrictRequiredReport>, unresolved: list<string>, unwalkable: list<string>} $analysis
     */
    private function evaluateStrictRequiredGate(?array $analysis): void
    {
        if ($analysis === null) {
            // Issue #221 alignment: strict_required's intersection is reliable
            // only when the full suite ran. A `--filter` subset can show a key
            // as "always present" simply because the broader suite's omissions
            // were excluded from the run. Skip the gate and emit a one-line
            // NOTE so the user understands why no drift block appeared.
            if ($this->strictRequiredMode !== StrictRequiredMode::Off) {
                $this->writeStderr(
                    '[OpenAPI Strict Required] NOTE: strict.required.run is skipped on partial runs (--filter / --testsuite / etc.) '
                    . "because the intersection requires the full suite to be reliable. Run without filters to evaluate the gate.\n",
                );
            }

            return;
        }

        ['reports' => $reports, 'unresolved' => $unresolved, 'unwalkable' => $unwalkable] = $analysis;

        foreach (StrictRequiredAsserter::renderNotes($unresolved, $unwalkable) as $note) {
            $this->writeStderr($note);
        }

        if ($reports === []) {
            return;
        }

        $isFatal = $this->strictRequiredMode === StrictRequiredMode::Fail;
        $message = StrictRequiredAsserter::renderMessage($reports, $isFatal);
        $this->writeStderr($message . "\n");
        Diagnostics::appendGithubStepSummaryStrictRequiredBlock(
            $this->githubSummaryPath,
            $message,
            $isFatal,
        );

        if (!$isFatal) {
            return;
        }

        $this->exitNonZero();
    }

    /**
     * @param null|list<StrictAdditionalPropertiesReport> $reports null when the mode is off
     */
    private function evaluateStrictAdditionalPropertiesGate(?array $reports): void
    {
        if ($reports === null || $reports === []) {
            return;
        }

        $isFatal = $this->strictAdditionalPropertiesMode === StrictAdditionalPropertiesMode::Fail;
        $message = StrictAdditionalPropertiesAsserter::renderMessage($reports, $isFatal);
        $this->writeStderr($message . "\n");
        Diagnostics::appendGithubStepSummaryStrictAdditionalPropertiesBlock(
            $this->partialRun === null ? $this->githubSummaryPath : null,
            $message,
            $isFatal,
        );

        if (!$isFatal) {
            return;
        }
        $this->exitNonZero();
    }

    /**
     * Issue #135: in sequential PHPUnit, evaluate the optional coverage
     * threshold after the report renders. Worker mode never reaches here
     * (the worker-token branch returns earlier) — the merge CLI is the gate
     * for paratest, so this method runs only on the in-process path.
     *
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     */
    private function evaluateThresholdGate(
        array $results,
        array $sdkResults,
        bool $includeHttp = true,
    ): void {
        if (
            (!$includeHttp || !$this->hasHttpThreshold()) &&
            $this->minSdkExerciseCoverage === null
        ) {
            return;
        }

        // Issue #438 alignment with the other partial-aware gates: a subset
        // run cannot prove a suite-wide coverage rate — `--testsuite=Feature`
        // reports the Feature-only rate against a threshold set for the whole
        // suite. Skip and say why, matching strict_required's shape.
        if ($this->partialRun !== null) {
            $this->emitThresholdGatePartialRunNote();

            return;
        }

        $evaluation = CoverageThresholdEvaluator::evaluate(
            $results,
            $sdkResults,
            $includeHttp ? $this->minEndpointCoverage : null,
            $includeHttp ? $this->minResponseCoverage : null,
            $this->minSdkExerciseCoverage,
            $includeHttp ? $this->minConstrainedResponseCoverage : null,
            $this->minCoverageStrict,
        );

        if ($evaluation['passed']) {
            return;
        }

        $this->writeStderr($evaluation['message']);

        if (!$this->minCoverageStrict) {
            return;
        }

        $this->exitNonZero();
    }

    private function hasHttpThreshold(): bool
    {
        return $this->minEndpointCoverage !== null ||
            $this->minResponseCoverage !== null ||
            $this->minConstrainedResponseCoverage !== null;
    }

    /**
     * Issue #691: what {@see self::evaluateThresholdGate()} is about to
     * decide, for the console summary line rendered before it runs.
     *
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     *
     * @return 'failed'|'off'|'passed'|'skipped'
     */
    private function thresholdGateStatus(array $results, array $sdkResults): string
    {
        $status = CoverageThresholdEvaluator::status(
            $results,
            $sdkResults,
            $this->minEndpointCoverage,
            $this->minResponseCoverage,
            $this->minSdkExerciseCoverage,
            $this->minConstrainedResponseCoverage,
        );

        return $status !== 'off' && $this->partialRun !== null ? 'skipped' : $status;
    }

    /**
     * Issue #135 review C2: when no spec produced any coverage, the
     * regular gate path never runs (the evaluator would receive an empty
     * results array and report 100% vacuously). A strict run must still
     * fail-fast — otherwise a CI that opted into the gate silently passes
     * when its tests didn't actually validate anything.
     */
    private function failOnEmptyResultsIfGated(bool $httpOnly = false): void
    {
        if (
            !$this->hasHttpThreshold() &&
            ($httpOnly || $this->minSdkExerciseCoverage === null)
        ) {
            return;
        }

        // Issue #438: `--testsuite=Unit` records zero contract coverage —
        // correctly. There is nothing wrong with the run; the gate simply
        // cannot be evaluated from it, so failing (or even warning) here
        // would punish every suite-selecting CI shard.
        if ($this->partialRun !== null) {
            $this->emitThresholdGatePartialRunNote();

            return;
        }

        $severity = $this->minCoverageStrict ? 'FATAL' : 'WARNING';
        $this->writeStderr(sprintf(
            '[OpenAPI Coverage] %s: ' . FailureCatalogue::tag('GSO406') . " no contract test coverage was recorded; configured threshold cannot be evaluated.\n",
            $severity,
        ));

        if (!$this->minCoverageStrict) {
            return;
        }

        $this->exitNonZero();
    }

    /**
     * One-line NOTE mirroring the strict_required partial-run skip, so a
     * user who configured the gate can see why no FAIL/WARN/FATAL line
     * appeared. Callers guarantee a threshold is configured and
     * `$partialRun` is non-null. Uses the branded `[Gesso]` prefix per the
     * v2 identity policy: identity-neutral categories (here
     * `[OpenAPI Coverage]`) are frozen at their v1.9 shape.
     */
    private function emitThresholdGatePartialRunNote(): void
    {
        $partialRun = $this->partialRun;
        if ($partialRun === null) {
            return;
        }

        $this->writeStderr(sprintf(
            '[Gesso] NOTE: the coverage threshold gate is skipped on partial runs (%s) '
            . "because a subset cannot prove a suite-wide coverage rate. Run the full suite to evaluate the gate.\n",
            $partialRun->reason,
        ));
    }

    /**
     * Issue #740: an enforcing worker cannot judge staleness from its share
     * of the suite, so it stages its hits for the merge, together with why
     * they might not prove anything. A named shard (`GESSO_SIDECAR_TOKEN`)
     * selects its share with `--testsuite` by design, so only its other
     * selection signals count as partial; a paratest worker gets the
     * orchestrator's flags, so every signal counts. Without a tracer, or
     * when no test was planned (an unknown `--testsuite`), the worker proves
     * nothing. The shard name, plus `/<TEST_TOKEN>` when paratest runs inside
     * the shard, identifies the sidecar so the merge can spot a duplicate.
     *
     * @return null|array<string, mixed>
     */
    private function baselineHitsState(): ?array
    {
        $enforcer = ViolationBaselineEnforcer::current();
        if ($enforcer === null) {
            return null;
        }

        $shard = trim((string) getenv('GESSO_SIDECAR_TOKEN'));
        $paratestWorker = trim((string) getenv('TEST_TOKEN'));
        $tracer = $this->baselineCompletionTracer;

        return $enforcer->exportState(
            partialRun: ($shard !== '' ? $this->namedShardPartialRun : $this->partialRun)?->reason,
            incomplete: match (true) {
                $tracer === null => 'completion unknown',
                $tracer->plannedTests() === 0 => 'no tests ran',
                $tracer->completedCleanly() => $tracer->separateProcessReason(),
                default => $tracer->describe(),
            },
            shard: match (true) {
                $shard === '' => null,
                $paratestWorker === '' => $shard,
                default => "{$shard}/{$paratestWorker}",
            },
        );
    }

    /**
     * Issue #865: fold in what process-isolated tests' child processes
     * recorded (written by {@see OpenApiCoverageExtension::shutdownChildProcess()}).
     * A file that cannot be read is not counted, so the tracer still sees a
     * child that did not report and the baseline keeps the #858 fallback.
     */
    private function importChildSidecars(): void
    {
        if ($this->childSidecarDir === null || !is_dir($this->childSidecarDir)) {
            return;
        }

        $reported = 0;
        foreach (glob($this->childSidecarDir . '/' . OpenApiCoverageExtension::CHILD_UNUSED_PREFIX . '*') ?: [] as $path) {
            $reported++;
            @unlink($path);
        }
        $unreadable = [];
        foreach (CoverageSidecarReader::listPaths($this->childSidecarDir) as $path) {
            try {
                $this->importChildSidecar(CoverageSidecarReader::read($path));
                $reported++;
            } catch (InvalidArgumentException|RuntimeException $e) {
                // Left uncounted: the run falls back as for a child that died.
                $unreadable[] = $e->getMessage();
            }
            @unlink($path);
        }
        @rmdir($this->childSidecarDir);

        if ($unreadable !== []) {
            $this->writeStderr(sprintf(
                "[Gesso] WARNING: %d child process report(s) could not be read (%s); their process-isolated tests count as child processes that did not report back.\n",
                count($unreadable),
                $unreadable[0],
            ));
        }

        $this->baselineCompletionTracer?->childProcessesReported($reported);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @throws InvalidArgumentException on a malformed half
     */
    private function importChildSidecar(array $payload): void
    {
        foreach ([
            'coverage' => $this->coverageTracker,
            'strictRequired' => $this->strictRequiredTracker,
            'strictAdditionalProperties' => $this->strictAdditionalPropertiesTracker,
            'sdkExercise' => $this->sdkExerciseCoverageTracker,
            'schemaBranches' => $this->schemaBranchTracker,
            'testIndex' => $this->testIndexTracker,
        ] as $half => $tracker) {
            if (isset($payload[$half])) {
                $tracker->importStateOn(self::childHalf($payload, $half));
            }
        }
        $collector = ViolationBaselineCollector::current();
        if (isset($payload['violations']) && $collector !== null) {
            foreach (ViolationBaselineFile::parseDocument(self::childHalf($payload, 'violations'))->sorted() as $fingerprint) {
                $collector->record($fingerprint);
            }
        }
        foreach (isset($payload['diagnostics']) ? self::childHalf($payload, 'diagnostics') : [] as $diagnostic) {
            if (!is_array($diagnostic) || !is_string($diagnostic[0] ?? null) || !(is_string($diagnostic[1] ?? null) || ($diagnostic[1] ?? null) === null)) {
                throw new InvalidArgumentException('Child sidecar "diagnostics" must list [message, note key] pairs.');
            }
            if ($diagnostic[1] === null) {
                $this->writeStderr($diagnostic[0]);
            } else {
                StrictRequiredPerCallChecker::replayNote($diagnostic[1], $diagnostic[0]);
            }
        }
        if (isset($payload['hits'])) {
            $keys = [];
            foreach (self::childHalf($payload, 'hits') as $key) {
                if (!is_string($key)) {
                    throw new InvalidArgumentException('Child sidecar "hits" must list fingerprint keys.');
                }
                $keys[] = $key;
            }
            ViolationBaselineEnforcer::current()?->markHitKeys($keys);
        }
    }

    private function writeWorkerSidecar(string $token, ?string $runId): void
    {
        $dir = $this->sidecarDir ?? CoverageSidecarWriter::defaultDir();

        // Issue #417: a generation-mode worker hands its collected
        // fingerprints to the merge CLI through the envelope's baseline
        // half — the per-worker view is a subset, so only the merged union
        // may reach ViolationBaselineFile::write(). One guidance line per
        // worker keeps a forgotten merge step from silently discarding the
        // demoted failures.
        $baselineDocument = null;
        $collector = $this->baselineGeneratePath === null ? null : ViolationBaselineCollector::current();
        if ($collector !== null) {
            $baselineDocument = ViolationBaselineFile::toDocument($collector->baseline());
            // Issue #863: a process-isolated test recorded nothing here, so
            // the merge refuses this half like the sequential write does.
            $baselineDocument['separateProcess'] = $this->baselineCompletionTracer?->separateProcessReason();
            $this->writeStderr(sprintf(
                "[Gesso] baseline: %d violation(s) staged in this worker's sidecar. Run `gesso coverage:merge --baseline=\"violations=%s\"` after the parallel run to write the merged baseline.\n",
                $collector->baseline()->count(),
                $this->baselineGeneratePath,
            ));
        }

        // Sidecar envelope carries coverage and the strict observations so
        // the merge CLI can aggregate the gates across all paratest workers
        // (Issue #226). A tracker that did not record leaves its half out:
        // an empty half would read as "recorded, saw nothing" (Issue #725).
        //
        // Issue #499: the deprecation half travels the same way. A worker
        // returns before the end-of-run report, so without this the residual
        // count would be empty for every parallel run — and an empty count is
        // exactly the "ready for the next major" signal.
        $coverageState = $this->coverageTracker->exportStateOn();
        $envelope = CoverageSidecarEnvelope::build(
            coverageState: $coverageState,
            strictRequiredState: $this->strictRequiredTracker->isRecording()
                ? $this->strictRequiredTracker->exportStateOn()
                : null,
            baselineDocument: $baselineDocument,
            strictAdditionalPropertiesState: $this->strictAdditionalPropertiesTracker->isRecording()
                ? $this->strictAdditionalPropertiesTracker->exportStateOn()
                : null,
            sdkExerciseState: $this->sdkExerciseCoverageTracker->exportStateOn(),
            deprecationsState: Deprecations::exportState(),
            baselineHitsState: $this->baselineHitsState(),
            schemaBranchesState: $this->schemaBranchTracker->isRecording()
                ? $this->schemaBranchTracker->exportStateOn()
                : null,
            specDigestsState: $this->specDigest ? $this->specDigestsState($coverageState['specs']) : null,
            testIndexState: $this->testIndexTracker->isRecording()
                ? $this->testIndexTracker->exportStateOn()
                : null,
        );

        try {
            CoverageSidecarWriter::write($dir, $token, $envelope, $runId);
        } catch (RuntimeException $e) {
            // The contract assertion that triggered notify() has already
            // passed; we don't fail the test run on sidecar I/O. But we
            // MUST drop a failure marker so the downstream merge CLI can
            // detect this worker is missing and exit non-zero. Without the
            // marker the merge would silently under-count coverage by one
            // worker's worth of data.
            $this->writeStderr("[OpenAPI Coverage] WARNING: failed to write sidecar (token={$token}): {$e->getMessage()}\n");
            CoverageSidecarWriter::writeFailureMarker($dir, $token, $e->getMessage(), $runId);

            // Issue #417 / #481: a lost sidecar cannot be recovered by the
            // marker alone — the marker write is itself best-effort, and
            // when it also fails (full disk, revoked permissions) the merge
            // sees N-1 complete halves and writes an incomplete baseline.
            // For the violation baseline that silently drops failures this
            // worker already demoted; for the coverage baseline it records
            // this worker's covered responses as uncovered, permanently
            // loosening the ratchet. Either way, fail the worker so the
            // parallel run cannot end green.
            //
            // Only generation runs need this: an enforcing worker stages
            // nothing, and a merge missing one worker's coverage fails loudly
            // with the "newly uncovered" listing instead of writing a file.
            $lostGeneration = match (true) {
                $baselineDocument !== null => "this worker's violations",
                $this->coverageBaselineGeneratePath !== null => "this worker's covered responses",
                default => null,
            };
            if ($lostGeneration !== null) {
                $this->writeStderr(sprintf(
                    '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO416') . " baseline generation could not stage %s in the sidecar; failing the worker so the parallel run does not produce an incomplete baseline.\n",
                    $lostGeneration,
                ));
                $this->exitNonZero();
            }
        }
    }

    /**
     * Issue #402: persist the violation baseline collected during a
     * generation run. A partial run refuses the write — a subset run would
     * produce an incomplete baseline that then fails CI on every violation
     * the filtered-out tests would have recorded — and exits non-zero so
     * the generation invocation surfaces the refusal instead of looking
     * like a successful (empty) generation.
     */
    private function writeBaselineFile(): void
    {
        if ($this->baselineGeneratePath === null) {
            return;
        }

        $collector = ViolationBaselineCollector::current();
        if ($collector === null) {
            // The extension installs the collector together with the path,
            // so a missing collector means a test seam constructed the
            // subscriber directly; nothing was recorded, nothing to write.
            return;
        }

        if ($this->partialRun !== null) {
            $this->writeStderr(sprintf(
                '[Gesso] WARNING: ' . FailureCatalogue::tag('GSO416') . " baseline generation refused on a partial run (%s) — a subset run would write an incomplete baseline. No file was written.\n",
                $this->partialRun->reason,
            ));
            $this->exitNonZero();

            return;
        }

        // Issue #858: a process-isolated test records nothing in this
        // process, so the file would lose the violations it meets.
        $separateProcess = $this->baselineCompletionTracer?->separateProcessReason();
        if ($separateProcess !== null) {
            $this->writeStderr(sprintf(
                '[Gesso] WARNING: ' . FailureCatalogue::tag('GSO416') . " baseline generation refused because %s — the baseline would lose the violations those tests meet. No file was written.\n",
                $separateProcess,
            ));
            $this->exitNonZero();

            return;
        }

        $agentWarning = BaselineGrowth::agentWarning($this->baselineGeneratePath, $collector->baseline());

        try {
            ViolationBaselineFile::write($this->baselineGeneratePath, $collector->baseline());
        } catch (RuntimeException $e) {
            $this->writeStderr('[Gesso] WARNING: ' . FailureCatalogue::tag('GSO010') . " {$e->getMessage()}\n");
            $this->exitNonZero();

            return;
        }

        $this->writeStderr(sprintf(
            "[Gesso] Baseline written: %d violation(s) → %s\n",
            $collector->baseline()->count(),
            $this->baselineGeneratePath,
        ) . $agentWarning);
    }

    /**
     * Issue #791: distinct violation baseline entries this run matched — on a
     * generation run, the entries it demoted.
     */
    private function baselineHits(): int
    {
        return $this->baselineGeneratePath !== null
            ? ViolationBaselineCollector::current()?->baseline()->count() ?? 0
            : ViolationBaselineEnforcer::current()?->hitCount() ?? 0;
    }

    /**
     * Write the one-line residual deprecation count, or nothing when no
     * deprecated surface was used in this run. {@see Deprecations::summaryLine()}
     * owns the wording; the subscriber only decides where it goes and that it
     * is stderr, for the reason recorded on `writeStderr()`.
     */
    private function reportDeprecations(): void
    {
        $line = Deprecations::summaryLine();
        if ($line === null) {
            return;
        }

        $this->writeStderr($line);
    }

    /**
     * Issue #402: end-of-run summary for an enforcement run — how much
     * baselined debt exists, how much of it still occurs, and which entries
     * no longer occur (stale, removable — the ratchet-down signal, matching
     * PHPStan's baseline behavior).
     *
     * Stale evaluation needs the full suite: a subset run cannot prove an
     * entry no longer occurs, so partial runs report entries/hits only and
     * never trip the `baseline_stale=fail` gate. Worker mode never reaches
     * this method (the worker-token branch returns earlier): workers stage
     * their hits and `gesso coverage:merge` evaluates the union (issue #740).
     */
    private function reportBaselineEnforcement(): void
    {
        $enforcer = ViolationBaselineEnforcer::current();
        if ($enforcer === null) {
            return;
        }

        $entries = $enforcer->baseline()->count();
        $hits = $enforcer->hitCount();

        if ($this->partialRun !== null) {
            $this->writeStderr(sprintf(
                "[Gesso] baseline: %d entries, %d hit. NOTE: stale evaluation is skipped on partial runs (%s) because a subset run cannot prove an entry no longer occurs. Run the full suite to evaluate removable entries.\n",
                $entries,
                $hits,
                $this->partialRun->reason,
            ));

            return;
        }

        if ($this->baselineStaleMode === BaselineStaleMode::Off) {
            $this->writeStderr(sprintf("[Gesso] baseline: %d entries, %d hit.\n", $entries, $hits));

            return;
        }

        // Stale evaluation is only trustworthy when the tracer can prove
        // every planned test finished with no defects. A truncated run
        // (--stop-on-* of any kind, hook failures) or a failed / errored /
        // skipped / incomplete test means later assertions may never have
        // run, so an unhit entry proves nothing — reporting it as removable
        // would mark still-live debt for deletion.
        if ($this->baselineCompletionTracer !== null && !$this->baselineCompletionTracer->completedCleanly()) {
            $this->writeStderr(sprintf(
                "[Gesso] baseline: %d entries, %d hit. NOTE: stale evaluation is skipped because the run did not complete cleanly (%s). Re-run with all tests passing to evaluate removable entries.\n",
                $entries,
                $hits,
                $this->baselineCompletionTracer->describe(),
            ));

            return;
        }

        // Issue #858: a passing process-isolated test may have met a
        // baselined violation in its child process, where no hit is counted.
        $separateProcess = $this->baselineCompletionTracer?->separateProcessReason();
        if ($separateProcess !== null) {
            $this->writeStderr(sprintf(
                "[Gesso] baseline: %d entries, %d hit. NOTE: stale evaluation is skipped because %s, so its hits cannot be counted.\n",
                $entries,
                $hits,
                $separateProcess,
            ));

            return;
        }

        $stale = $enforcer->staleEntries();
        $this->writeStderr(sprintf(
            "[Gesso] baseline: %d entries, %d hit, %d stale (removable).\n",
            $entries,
            $hits,
            count($stale),
        ));

        if ($stale === []) {
            return;
        }

        $isFatal = $this->baselineStaleMode === BaselineStaleMode::Fail;
        $this->writeStderr(ViolationBaselineEnforcer::renderStaleMessage($stale, $isFatal));
        Diagnostics::appendGithubStepSummaryBaselineStaleBlock(
            $this->githubSummaryPath,
            ViolationBaselineEnforcer::renderStaleListing($stale),
            $isFatal,
        );

        if ($isFatal) {
            $this->exitNonZero();
        }
    }

    /**
     * Issue #481: generate or enforce the coverage baseline — the set-based
     * replacement for `min_response_coverage`. Generation writes today's
     * uncovered responses; enforcement fails the run for any uncovered
     * response the committed file does not list, and reports entries that
     * are covered now as stale.
     *
     * Both halves need the full suite: a subset run leaves most responses
     * uncovered, which would either bake a bogus baseline or report every
     * filtered-out response as a regression. Partial runs are skipped with a
     * NOTE, mirroring the threshold gate. Enforcement additionally requires
     * the run to have completed cleanly — a failed or truncated test never
     * reached its contract assertion, so its responses would be reported as
     * newly uncovered on top of the failure the user is already looking at.
     *
     * @param array<string, CoverageResult> $results
     */
    private function handleCoverageBaseline(array $results): void
    {
        if ($this->coverageBaselineGeneratePath !== null) {
            $this->writeCoverageBaselineFile($results);

            return;
        }

        $baseline = $this->coverageBaseline;
        if ($baseline === null) {
            return;
        }

        if ($this->partialRun !== null) {
            $this->writeStderr(sprintf(
                '[Gesso] NOTE: the coverage baseline gate is skipped on partial runs (%s) '
                . "because a subset run leaves responses uncovered that the full suite covers. Run the full suite to evaluate the gate.\n",
                $this->partialRun->reason,
            ));

            return;
        }

        if ($this->baselineCompletionTracer !== null && !$this->baselineCompletionTracer->completedCleanly()) {
            $this->writeStderr(sprintf(
                "[Gesso] NOTE: the coverage baseline gate is skipped because the run did not complete cleanly (%s); responses of tests that never reached their contract assertion would be reported as newly uncovered. Re-run with all tests passing to evaluate the gate.\n",
                $this->baselineCompletionTracer->describe(),
            ));

            return;
        }

        if ($results === []) {
            // Same hazard as the threshold gate's empty-results branch: the
            // uncovered set would be empty for lack of data, not for lack of
            // gaps, and the gate would pass a run that validated nothing.
            $this->writeStderr(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO406') . " no contract test coverage was recorded; the coverage baseline gate cannot be evaluated.\n",
            );
            $this->exitNonZero();

            return;
        }

        $verdict = CoverageBaselineEvaluator::renderVerdict(
            $baseline,
            $results,
            $this->coverageBaselineStaleMode,
            'GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit',
        );
        $this->writeStderr($verdict['message']);

        if ($verdict['failed']) {
            $this->exitNonZero();
        }
    }

    /**
     * @param array<string, CoverageResult> $results
     */
    private function writeCoverageBaselineFile(array $results): void
    {
        $path = $this->coverageBaselineGeneratePath;
        if ($path === null) {
            return;
        }

        if ($this->partialRun !== null) {
            $this->writeStderr(sprintf(
                '[Gesso] WARNING: ' . FailureCatalogue::tag('GSO416') . " coverage baseline generation refused on a partial run (%s) — a subset run would record responses the full suite covers. No file was written.\n",
                $this->partialRun->reason,
            ));
            $this->exitNonZero();

            return;
        }

        if ($results === []) {
            $this->writeStderr(
                '[Gesso] WARNING: ' . FailureCatalogue::tag('GSO416') . " coverage baseline generation refused because no contract test coverage was recorded; the file would list every declared response. No file was written.\n",
            );
            $this->exitNonZero();

            return;
        }

        $baseline = CoverageBaselineEvaluator::collect($results);
        $agentWarning = BaselineGrowth::agentWarning($path, $baseline);

        try {
            CoverageBaselineFile::write($path, $baseline);
        } catch (RuntimeException $e) {
            $this->writeStderr('[Gesso] WARNING: ' . FailureCatalogue::tag('GSO010') . " {$e->getMessage()}\n");
            $this->exitNonZero();

            return;
        }

        $this->writeStderr(sprintf(
            "[Gesso] Coverage baseline written: %d uncovered response(s) → %s\n",
            $baseline->count(),
            $path,
        ) . $agentWarning);
    }

    /**
     * PHPUnit does not propagate subscriber failures to the exit code, so a
     * fatal gate or a failed baseline generation must terminate the process
     * itself to be visible to CI.
     *
     * The exit is registered for shutdown, which runs after PHPUnit has
     * finished and overrides PHPUnit's own exit status, and
     * {@see DeferredGateExit} stops the remaining gate work. Issue #890: under
     * PHPUnit's JSON output this keeps stdout one complete document. Issue
     * #931: PHPUnit 13.5 reports an exit inside an event subscriber as a
     * premature end with status 2.
     */
    private function exitNonZero(): void
    {
        if ($this->stderrWriter === null) {
            Diagnostics::flushStderr();
        }
        if ($this->exitHandler !== null) {
            ($this->exitHandler)(1);

            return;
        }

        register_shutdown_function(static function (): never {
            exit(1);
        });

        throw new DeferredGateExit();
    }

    /**
     * Issue #741: results stay `[]` when no validation ran, so the
     * `#[SkipOpenApi]` skips are listed straight from the tracker instead.
     */
    private function reportAttributeSkipsWithoutResults(): void
    {
        $rows = [];
        foreach ($this->specs as $spec) {
            $rows[$spec] = $this->coverageTracker->attributeSkipRowsOn($spec);
        }
        $note = ConsoleCoverageRenderer::renderSkipOnlyNote($rows);
        if ($note !== '') {
            $this->writeStderr($note);
        }
    }

    private function writeStderr(string $message): void
    {
        ($this->stderrWriter ?? Diagnostics::stderr(...))($message);
    }

    /**
     * @return array<string, CoverageResult>
     */
    private function computeAllResults(): array
    {
        return $this->reportWriter()->computeResults($this->specs, $this->coverageTracker);
    }

    /**
     * @return array<string, SdkExerciseCoverageResult>
     */
    private function computeAllSdkResults(): array
    {
        return $this->reportWriter()->computeSdkResults($this->specs, $this->sdkExerciseCoverageTracker);
    }

    /** Subscriber severity: a failed report write warns and never drives the exit code. */
    private function reportWriter(): CoverageReportWriter
    {
        return new CoverageReportWriter($this->writeStderr(...), 'WARNING');
    }

    /**
     * Issue #1014: the digest of every spec this worker recorded coverage on.
     * A spec that no longer loads is left out, so the merge counts this
     * worker as missing for it.
     *
     * @param array<string, mixed> $coveredSpecs
     *
     * @return array{version: int, digests: object}
     */
    private function specDigestsState(array $coveredSpecs): array
    {
        $this->restoreSpecLoaderConfigurationIfReset();
        $digests = [];
        foreach ($coveredSpecs as $spec => $unused) {
            $digest = SpecDigest::forLoaded((string) $spec);
            if ($digest !== null) {
                $digests[(string) $spec] = $digest;
            }
        }

        // An object: spec names "0", "1", … would otherwise encode as a list.
        return ['version' => SpecDigest::VERSION, 'digests' => (object) $digests];
    }

    private function restoreSpecLoaderConfigurationIfReset(): void
    {
        if ($this->loaderConfiguration !== null && OpenApiSpecLoader::exportConfiguration() === null) {
            OpenApiSpecLoader::configure(...$this->loaderConfiguration);
        }
    }

    /**
     * Write every configured report, then the GITHUB_STEP_SUMMARY append —
     * or none of them on a partial run.
     *
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     */
    private function writeReports(array $results, array $sdkResults, bool $showSdk): void
    {
        if ($this->partialRun !== null) {
            $this->emitPartialRunSkipWarning($this->partialRun);

            // Skip every persistent artifact — output_file, junit_output,
            // json_output, html_output, AND the GITHUB_STEP_SUMMARY append
            // below — to honour issue #221: a partial run must never
            // mutate a committed coverage doc or a CI summary that
            // outlives the terminal session.
            return;
        }

        $writer = $this->reportWriter();
        $writer->writeReports($results, $sdkResults, $showSdk, $this->outputFile, $this->junitOutput, $this->jsonOutput, $this->htmlOutput);
        $writer->appendGithubStepSummary($results, $sdkResults, $showSdk, $this->githubSummaryPath);
    }

    /**
     * Issue #221: emit a single stderr WARNING enumerating the persistent
     * artifacts we are choosing not to write because PHPUnit is running a
     * subset of the suite. Silent when no persistent target is configured
     * (a `--filter` run without report files has nothing to skip and
     * a WARNING would be noise).
     */
    private function emitPartialRunSkipWarning(PartialRunDecision $decision): void
    {
        $targets = [];
        if ($this->outputFile !== null) {
            $targets[] = 'coverage.report_output.markdown';
        }
        if ($this->junitOutput !== null) {
            $targets[] = 'coverage.report_output.junit';
        }
        if ($this->jsonOutput !== null) {
            $targets[] = 'coverage.report_output.json';
        }
        if ($this->htmlOutput !== null) {
            $targets[] = 'coverage.report_output.html';
        }
        if ($this->githubSummaryPath !== null) {
            $targets[] = 'GITHUB_STEP_SUMMARY';
        }

        if ($targets === []) {
            return;
        }

        $this->writeStderr(sprintf(
            "[OpenAPI Coverage] WARNING: Skipping %s write because PHPUnit is running a partial subset (%s). Coverage reports are not written on partial runs to avoid overwriting persistent docs with subset data. Re-run the full suite to refresh.\n",
            implode(', ', $targets),
            $decision->reason,
        ));
    }
}
