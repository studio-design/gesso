<?php

declare(strict_types=1);

namespace Studio\Gesso\PHPUnit;

use const DEBUG_BACKTRACE_IGNORE_ARGS;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const SORT_STRING;

use InvalidArgumentException;
use PHPUnit\Event\EventFacadeIsSealedException;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use ReflectionEnum;
use RuntimeException;
use Studio\Gesso\Attribute\BoundToOpenApiEnum;
use Studio\Gesso\Baseline\BaselineFileFormat;
use Studio\Gesso\Baseline\BaselineGrowth;
use Studio\Gesso\Baseline\BaselineStaleMode;
use Studio\Gesso\Baseline\CoverageBaseline;
use Studio\Gesso\Baseline\CoverageBaselineFile;
use Studio\Gesso\Baseline\EnumBindingBaselineFile;
use Studio\Gesso\Baseline\InvalidBaselineConfigurationException;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Config\ConfigurationBridge;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Coverage\CoverageSidecarWriter;
use Studio\Gesso\Coverage\CoverageThresholdEvaluator;
use Studio\Gesso\Coverage\InvalidCoverageOutputPathException;
use Studio\Gesso\Coverage\InvalidThresholdConfigurationException;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\Exception\EnumBindingException;
use Studio\Gesso\Exception\EnumBindingReason;
use Studio\Gesso\Exception\EnumDriftException;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\SpecFileNotFoundException;
use Studio\Gesso\Fuzz\SchemaValueValidator;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Internal\EnumScanner;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\PartialRunDecision;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\Schema\EnumDriftAsserter;
use Studio\Gesso\Schema\EnumDriftReport;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\UnresolvedRef;
use Studio\Gesso\Validation\Request\AcknowledgedSecuritySchemes;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesMode;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesPerCallChecker;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesPerCallMode;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredMode;
use Studio\Gesso\Validation\Strict\StrictRequiredPerCallChecker;
use Studio\Gesso\Validation\Strict\StrictRequiredPerCallMode;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\DiscriminatorEnforcement;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\StatusCodePatternSet;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;

use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_slice;
use function array_unshift;
use function array_values;
use function bin2hex;
use function class_exists;
use function count;
use function ctype_digit;
use function debug_backtrace;
use function dirname;
use function escapeshellarg;
use function explode;
use function getcwd;
use function getenv;
use function getmypid;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_string;
use function is_writable;
use function json_decode;
use function json_encode;
use function ksort;
use function method_exists;
use function mkdir;
use function putenv;
use function random_bytes;
use function realpath;
use function register_shutdown_function;
use function rtrim;
use function spl_autoload_call;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function sys_get_temp_dir;
use function touch;
use function trim;

final class OpenApiCoverageExtension implements ChildProcessHook
{
    /**
     * Default location used by paratest workers when no `sidecar_dir`
     * parameter is configured. Kept stable across runs so the merge CLI
     * can find it without coordination, and namespaced enough that other
     * tools won't collide with it.
     */
    public const DEFAULT_SIDECAR_SUBDIR = CoverageSidecarWriter::DEFAULT_SUBDIR;

    /**
     * Issue #865: the marker a child process leaves when it never touched Gesso.
     *
     * @internal
     */
    public const CHILD_UNUSED_PREFIX = 'unused-';

    /**
     * Issue #865: what a process-isolated test's child process applies, and
     * where it leaves its observations for the parent, as JSON. Set by the
     * parent, inherited by the child.
     */
    private const CHILD_PROCESS_ENV = 'GESSO_CHILD_PROCESS';

    /**
     * Issue #865: the settings a child process applied, or null while the
     * test has not loaded Gesso.
     *
     * @var null|array<string, mixed>
     */
    private ?array $childSettings = null;

    public static function defaultSidecarDir(): string
    {
        return CoverageSidecarWriter::defaultDir();
    }

    /**
     * Redirect STDERR writes to a test-supplied stream.
     *
     * @param null|resource $stream
     *
     * @internal
     */
    public static function overrideStderrForTesting($stream): void
    {
        Diagnostics::overrideStderrForTesting($stream);
    }

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        try {
            $parameters = ExtensionParameters::load(
                $parameters,
                $configuration->hasConfigurationFile() ? dirname($configuration->configurationFile()) : null,
            );
            $this->setupExtension(
                $facade,
                $parameters,
                getenv('GITHUB_STEP_SUMMARY') ?: null,
                self::detectPartialRun($configuration, $parameters),
                self::detectPartialRun($configuration, $parameters, ignoreTestSuites: true),
                // Issue #890: `--json` exists from PHPUnit 13.5.
                self::readOptionalFlag($configuration, 'outputIsJson'),
            );
        } catch (EnumBindingException|EnumDriftException|InvalidBaselineConfigurationException|InvalidCoverageOutputPathException|InvalidGessoConfigurationException|InvalidOpenApiSpecException|InvalidStrictRequiredConfigurationException|InvalidThresholdConfigurationException|InvalidValidationPolicyConfigurationException|SpecFileNotFoundException) {
            // setupExtension() has already written a FATAL line to stderr and
            // (if GITHUB_STEP_SUMMARY is set) appended a fatal block to it.
            // PHPUnit's ExtensionBootstrapper::bootstrap() wraps this call in
            // catch(Throwable) and demotes it to testRunnerTriggeredPhpunitWarning,
            // which only fails the run when consumers opt in via
            // failOnPhpunitWarning (or failOnAllIssues). Depending on that
            // would re-open the silent-pass hole this extension exists to
            // close, so force a non-zero exit here. fflush guards against
            // output ordering surprises on exit().
            Diagnostics::flushStderr();

            exit(1);
        }
    }

    /**
     * Issue #865 (PHPUnit 13.4+): apply the run's configuration inside a
     * process-isolated test's child process, so the violation baseline and
     * the validation policy hold there too. Nothing happens until the test
     * first loads a Gesso class, so an isolated test that does not use Gesso
     * pays nothing; the parent resolved every setting already, so the child
     * reads neither gesso.php nor the baseline file up front.
     *
     * If the run state is already loaded (a preloaded or restored parent's
     * files, a bootstrap that used Gesso), a later Gesso autoload may never
     * come, so the settings apply at once. Every adapter assertion reaches
     * the run state before it validates (the trackers, the baseline slots
     * and `ViolationBaselineCollector::uncap()` live there), which makes it
     * the one class worth checking.
     *
     * `$facade` is `object`, a wider type than PHPUnit 13.4's
     * `ChildProcessFacade`, so the signature names no class that PHPUnit 12
     * lacks. It is used only for the test index (issue #1107): PHPUnit
     * announces the running test before that test loads Gesso, so a tracker
     * outside the run state notes it, and joins the run state when the
     * settings apply.
     *
     * @internal
     */
    public function bootstrapChildProcess(Configuration $configuration, object $facade, ParameterCollection $parameters): void
    {
        $raw = getenv(self::CHILD_PROCESS_ENV);
        if ($raw === false || $raw === '') {
            return;
        }

        $this->childSettings = null;
        $testIndexTracker = null;
        // Before the hook below, which these classes would trigger.
        if (method_exists($facade, 'registerSubscribers') && (json_decode($raw, true)['recording'][3] ?? false) === true) {
            $testIndexTracker = new TestIndexTracker();
            $facade->registerSubscribers(...TestIndexSubscribers::for($testIndexTracker));
        }
        $apply = function () use ($raw, $testIndexTracker): void {
            $settings = json_decode($raw, true);
            if (is_array($settings)) {
                $this->childSettings = $settings;
                if ($testIndexTracker !== null) {
                    TestIndexTracker::setCurrent($testIndexTracker);
                }
                self::applyChildSettings($settings);
            }
        };
        if (class_exists(RunState::class, false)) {
            $apply();

            return;
        }

        $hook = static function (string $class) use ($apply, &$hook): void {
            if (!str_starts_with($class, 'Studio\\Gesso\\')) {
                return;
            }
            spl_autoload_unregister($hook);
            // Declared first: PHP refuses a nested autoload of a class that is
            // being autoloaded, and the settings may use this very class.
            spl_autoload_call($class);
            $apply();
        };
        spl_autoload_register($hook, prepend: true);
    }

    /**
     * Issue #865: hand the child process's observations to the parent. A
     * child that never loaded Gesso leaves an empty marker, so the parent
     * still counts it as reported.
     *
     * @internal
     */
    public function shutdownChildProcess(): void
    {
        $settings = $this->childSettings;
        if ($settings === null) {
            $raw = getenv(self::CHILD_PROCESS_ENV);
            $dir = $raw === false ? null : json_decode($raw, true)['dir'] ?? null;
            // A Gesso class loaded without the hook (preloading) may have
            // recorded something; reporting nothing keeps the #858 fallback.
            if (is_string($dir) && !class_exists(RunState::class, false) && (is_dir($dir) || @mkdir($dir, 0o700, true))) {
                @touch($dir . '/' . self::CHILD_UNUSED_PREFIX . bin2hex(random_bytes(8)));
            }

            return;
        }

        $slots = RunState::slots();
        $collected = $slots->baselineCollector?->baseline();
        CoverageSidecarWriter::write($settings['dir'], bin2hex(random_bytes(8)), array_filter([
            'coverage' => $slots->coverage?->exportStateOn(),
            'strictRequired' => $slots->strictRequired?->isRecording() === true ? $slots->strictRequired->exportStateOn() : null,
            'strictAdditionalProperties' => $slots->strictAdditionalProperties?->isRecording() === true ? $slots->strictAdditionalProperties->exportStateOn() : null,
            'sdkExercise' => $slots->sdkExercise?->exportStateOn(),
            'schemaBranches' => $slots->schemaBranches?->isRecording() === true ? $slots->schemaBranches->exportStateOn() : null,
            'testIndex' => $slots->testIndex?->isRecording() === true ? $slots->testIndex->exportStateOn() : null,
            'violations' => $collected === null || $collected->count() === 0 ? null : ViolationBaselineFile::toDocument($collected),
            'hits' => $slots->baselineEnforcer?->hitKeys() ?: null,
            'diagnostics' => $slots->childDiagnostics ?: null,
        ], static fn(mixed $half): bool => $half !== null));
    }

    /**
     * Exposed for testing: accepts the injectable parts of bootstrap without
     * requiring a real PHPUnit `Configuration`, which is a `final readonly`
     * class with over 150 ctor parameters and is not reasonable to stub.
     *
     * `$facade` is nullable so unit tests can exercise the eager-load path
     * without supplying a real `Facade`. Its shape changed between PHPUnit
     * 11/12 (class) and 13 (interface), so a portable stub is not possible;
     * skipping subscriber registration in tests is the clean fix.
     *
     * @internal
     */
    public function setupExtension(
        ?Facade $facade,
        ExtensionParameters|ParameterCollection $parameters,
        ?string $githubSummaryPath,
        ?PartialRunDecision $partialRun = null,
        ?PartialRunDecision $namedShardPartialRun = null,
        bool $phpunitPrintsJson = false,
    ): void {
        if ($parameters instanceof ParameterCollection) {
            $parameters = ExtensionParameters::load($parameters);
        }

        // Issue #865: every setting a process-isolated test's child process
        // must apply, resolved here once; see applyChildSettings(). A new
        // run-wide switch below needs its entry here too.
        $child = [];

        $basePath = null;
        if ($parameters->has('spec_base_path')) {
            $basePath = $parameters->get('spec_base_path');
            if (!str_starts_with($basePath, '/')) {
                $basePath = getcwd() . '/' . $basePath;
            }
        }
        $stripPrefixes = $parameters->has('strip_prefixes') ? $parameters->strings('strip_prefixes') : null;
        YamlDocumentCache::configure(
            self::resolveBooleanFlag($parameters, 'spec_cache', true),
            $parameters->has('spec_cache_dir') ? $parameters->get('spec_cache_dir') : null,
        );
        $child['yamlCache'] = YamlDocumentCache::directory();
        self::configureSpecLoader($basePath, $stripPrefixes);
        $child['basePath'] = $basePath;
        $child['stripPrefixes'] = $stripPrefixes;

        $specs = $parameters->has('specs') ? $parameters->strings('specs') : [];
        if ($specs === []) {
            $message = 'no OpenAPI spec selected: neither spec.names nor spec.default is set.';
            $documents = $basePath === null ? GessoConfig::rootSpecSentence($parameters->directory) : ConfigurationBridge::specDocumentsSentence($basePath);
            Diagnostics::stderr(
                '[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO901') . ' ' . rtrim("{$message} {$documents}") . "\n"
                . "  Action: set 'spec' => ['default' => '<name>'] in gesso.php.\n",
            );

            throw new InvalidGessoConfigurationException($message);
        }

        // Eager-load every registered spec so structural problems surface at
        // PHPUnit bootstrap (hard fail via bootstrap()) rather than being
        // silently swallowed when a test happens not to exercise the broken
        // spec. A spec named in `specs=` that doesn't resolve to a file is a
        // configuration error — not a stale leftover — so it is fatal too
        // (issue #134). Defensive warn-and-continue for missing files lives
        // downstream in CoverageReportSubscriber / CoverageMergeCommand,
        // where a mid-run unlink shouldn't lose the report.
        foreach ($specs as $spec) {
            try {
                $broken = UnresolvedRef::summary(OpenApiSpecLoader::loadConfined($spec));
                // The process that starts parallel workers prints it for them.
                if ($broken !== null && getenv('TEST_TOKEN') === false) {
                    Diagnostics::stderr(
                        '[OpenAPI Coverage] WARNING: ' . FailureCatalogue::tag('GSO305') . " spec '{$spec}': {$broken}\n"
                        . "  Action: run `vendor/bin/gesso doctor` to list every broken reference.\n",
                        'unresolved-refs:' . $spec,
                    );
                }
            } catch (SpecFileNotFoundException $e) {
                Diagnostics::stderr(
                    '[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO011') . " spec '{$spec}' from gesso.php (spec.names or spec.default) is not loadable: {$e->getMessage()}\n"
                    . "  Action: put {$spec}.json, .yaml or .yml under spec.base_path, or correct the name in gesso.php.\n",
                );
                Diagnostics::appendGithubStepSummaryFatalSpecBlock($githubSummaryPath, $spec, FailureCatalogue::tag('GSO011') . ' ' . $e->getMessage());

                throw $e;
            } catch (InvalidOpenApiSpecException $e) {
                Diagnostics::stderr('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO011') . " Invalid OpenAPI spec '{$spec}': {$e->getMessage()}\n");
                Diagnostics::appendGithubStepSummaryFatalSpecBlock($githubSummaryPath, $spec, FailureCatalogue::tag('GSO011') . ' ' . $e->getMessage());

                throw $e;
            }
        }

        // Issue #402: violation baseline generation. `baseline_file` names
        // the committed baseline; the run only demotes failures when the
        // user explicitly asked for a generation run via the environment
        // variable, so a plain `vendor/bin/phpunit` never masks violations.
        $baselineFile = self::resolveBaselineFileParameter($parameters, 'baseline_file');

        // Issue #481: the coverage baseline is the set-based counterpart —
        // same generation entry point, its own committed file.
        $coverageBaselineFile = self::resolveBaselineFileParameter($parameters, 'coverage_baseline_file');

        // Issue #661: the enum binding baseline is checked by the bootstrap
        // enum drift scan below, so it resolves before the other two
        // baselines' wiring.
        $enumBindingBaselineFile = self::resolveBaselineFileParameter($parameters, 'enum_binding_baseline_file');
        $enumBindingBaselineStaleMode = self::resolveBaselineStaleMode(
            $parameters,
            'enum_binding_baseline_stale',
            'enum_bindings',
            $enumBindingBaselineFile !== null,
        );
        if ($enumBindingBaselineFile !== null) {
            self::guardEnumBindingBaselineFile($parameters, $enumBindingBaselineFile, $baselineFile, $coverageBaselineFile);
        }

        $generationRequested = BaselineFileFormat::generationRequested();

        // The other two baselines refuse generation on a partial run; writing
        // only the enum file would leave the three files from different runs.
        $enumBindingGenerationRefusal = null;
        if ($partialRun !== null && ($baselineFile !== null || $coverageBaselineFile !== null)) {
            $enumBindingGenerationRefusal = sprintf(
                'this is a partial run (%s), on which baseline.violations and baseline.coverage are not generated either',
                $partialRun->reason,
            );
        }

        self::runEnumDriftCheck(
            $parameters,
            $githubSummaryPath,
            $specs,
            $enumBindingBaselineFile,
            $enumBindingBaselineStaleMode,
            $generationRequested,
            $enumBindingGenerationRefusal,
        );

        $outputFile = null;
        if ($parameters->has('output_file')) {
            $outputFile = $parameters->get('output_file');
            if (!str_starts_with($outputFile, '/')) {
                $outputFile = getcwd() . '/' . $outputFile;
            }
        }

        $junitOutput = self::resolveOutputPathParameter($parameters, 'junit_output', $githubSummaryPath);
        $jsonOutput = self::resolveOutputPathParameter($parameters, 'json_output', $githubSummaryPath);
        $htmlOutput = self::resolveOutputPathParameter($parameters, 'html_output', $githubSummaryPath);

        // Issue #282: run-wide validation failure output selection. Only a
        // valid parameter reaches ValidationOutput::use(); the environment
        // variable keeps priority inside ValidationOutput::format() itself.
        if ($parameters->has('validation_output') && trim($parameters->get('validation_output')) !== '') {
            $rawValidationOutput = $parameters->get('validation_output');
            $validationOutput = ValidationOutputFormat::tryFrom(strtolower(trim($rawValidationOutput)));

            if ($validationOutput === null) {
                // An invalid value never changes the selection — a prior
                // ValidationOutput::use() from a test bootstrap survives,
                // mirroring how ValidationOutput::format() treats an invalid
                // environment value.
                //
                // [Gesso] rather than [OpenAPI Coverage]: the setting selects
                // gesso-wide validation failure output, and the migration
                // baseline pins identity-neutral prefix counts (ADR 0001) —
                // new diagnostics go through the branded channel.
                Diagnostics::stderr("[Gesso] WARNING: Invalid validation_output parameter '{$rawValidationOutput}'. Valid values: text, json, agent, auto. Falling back to the configured format.\n");
            } else {
                ValidationOutput::use($validationOutput);
                $child['validationOutput'] = $validationOutput->value;
            }
        }

        $consoleOutput = ConsoleOutput::resolve(
            $parameters->has('console_output') ? $parameters->get('console_output') : null,
        );

        $sidecarDir = null;
        if ($parameters->has('sidecar_dir')) {
            $sidecarDir = $parameters->get('sidecar_dir');
            if (!str_starts_with($sidecarDir, '/')) {
                $sidecarDir = getcwd() . '/' . $sidecarDir;
            }
        }

        // Resolve baseline_stale before any baseline wiring so a typo'd or
        // orphaned parameter aborts bootstrap first (fail-loud policy).
        $baselineStaleMode = self::resolveBaselineStaleMode(
            $parameters,
            'baseline_stale',
            'violations',
            $baselineFile !== null,
        );
        $coverageBaselineStaleMode = self::resolveBaselineStaleMode(
            $parameters,
            'coverage_baseline_stale',
            'coverage',
            $coverageBaselineFile !== null,
        );

        if ($generationRequested && $baselineFile === null && $coverageBaselineFile === null && $enumBindingBaselineFile === null) {
            // A generation run with nowhere to write would complete "green"
            // (all failures demoted) and then drop every recorded violation
            // on the floor — abort bootstrap instead.
            Diagnostics::stderr(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " GESSO_BASELINE_GENERATE is set but none of `baseline.violations`, `baseline.coverage` and `baseline.enum_bindings` is configured.\n"
                . "  Action: set `'baseline' => ['violations' => 'gesso-baseline.json']` (violations),\n"
                . "          `'baseline' => ['coverage' => 'gesso-coverage-baseline.json']` (coverage) and/or\n"
                . "          `'baseline' => ['enum_bindings' => 'gesso-enum-binding-baseline.json']` (enum bindings) in gesso.php.\n",
            );

            throw new InvalidBaselineConfigurationException(
                'GESSO_BASELINE_GENERATE requires baseline.violations, baseline.coverage or baseline.enum_bindings in gesso.php.',
            );
        }

        // Issue #481: enforcement loads and validates the committed file at
        // bootstrap for the same fail-loud reason as the violation baseline.
        // Worker processes load it too and then never evaluate it (the
        // subscriber's worker branch returns early) — `gesso coverage:merge`
        // is the gate for parallel runs.
        $coverageBaseline = null;
        $coverageBaselineGeneratePath = null;
        if ($generationRequested) {
            $coverageBaselineGeneratePath = $coverageBaselineFile;
        } elseif ($coverageBaselineFile !== null) {
            $coverageBaseline = self::readCoverageBaseline($coverageBaselineFile);
        }

        ViolationBaselineCollector::resetCurrent();
        ViolationBaselineEnforcer::resetCurrent();
        $baselineGeneratePath = null;
        if ($generationRequested && $baselineFile !== null) {
            // Issue #417: paratest workers (TEST_TOKEN set) run generation
            // like a sequential run — the collector demotes failures and the
            // subscriber's worker branch stages the fingerprints in the
            // sidecar envelope for `gesso coverage:merge --baseline-file`
            // to union into the committed file.
            ViolationBaselineCollector::setCurrent(new ViolationBaselineCollector());
            $baselineGeneratePath = $baselineFile;
            $child['baselineGenerate'] = true;
        } elseif (!$generationRequested && $baselineFile !== null) {
            // Issue #402: enforcement. A configured baseline_file that cannot
            // be loaded is FATAL — swallowing a typo'd path or a corrupted
            // file would silently disable suppression (all-red run) or, worse,
            // look like "no known violations" to anyone reading the config.
            try {
                $baseline = ViolationBaselineFile::read($baselineFile);
            } catch (InvalidArgumentException $e) {
                Diagnostics::stderr(
                    '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO010') . " baseline.violations could not be loaded: {$e->getMessage()}\n"
                    . "  Action: generate it with `GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit`, fix the path, or remove `baseline.violations` from gesso.php.\n",
                );

                throw new InvalidBaselineConfigurationException(
                    'baseline.violations could not be loaded: ' . $e->getMessage(),
                    previous: $e,
                );
            }

            ViolationBaselineEnforcer::setCurrent(new ViolationBaselineEnforcer($baseline));
            $child['baselineFile'] = $baselineFile;
        }

        // Resolve strict first so threshold validation can promote bad values
        // to FATAL when the user opted in to fail-fast (issue #135 review C1).
        $minCoverageStrict = self::resolveBooleanFlag($parameters, 'min_coverage_strict', true);
        $minEndpointCoverage = self::resolveThresholdParameter($parameters, 'min_endpoint_coverage', $minCoverageStrict);
        $minResponseCoverage = self::resolveThresholdParameter($parameters, 'min_response_coverage', $minCoverageStrict);
        $minSdkExerciseCoverage = self::resolveThresholdParameter($parameters, 'min_sdk_exercise_coverage', $minCoverageStrict);
        $minConstrainedResponseCoverage = self::resolveThresholdParameter($parameters, 'min_constrained_response_coverage', $minCoverageStrict);

        // Issue #229: install fresh tracker instances for this run and point
        // current() (read by the Laravel trait that can't take DI) at them.
        // Replacing the locator instance gives us a clean
        // start without depending on a process-global ::reset(); the previous
        // bootstrap-reset pattern is preserved by the fresh instances. Test
        // seams that invoke setupExtension() multiple times in one PHP
        // process re-install fresh instances each call, dropping any state
        // accumulated since the previous bootstrap. Worker observations are
        // aggregated across paratest workers via the sidecar envelope
        // (Issue #226); the run-level instances installed here are exactly
        // what the merge CLI's tracker reconstructs from those sidecars.
        $coverageTracker = new OpenApiCoverageTracker();
        $strictRequiredTracker = new StrictRequiredTracker();
        $strictAdditionalPropertiesTracker = new StrictAdditionalPropertiesTracker();
        $sdkExerciseCoverageTracker = new SdkExerciseCoverageTracker();
        $schemaBranchTracker = new SchemaBranchTracker();
        $testIndexTracker = new TestIndexTracker();
        OpenApiCoverageTracker::resetCurrent();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        SchemaBranchTracker::resetCurrent();
        TestIndexTracker::resetCurrent();
        OpenApiCoverageTracker::setCurrent($coverageTracker);
        StrictRequiredTracker::setCurrent($strictRequiredTracker);
        StrictAdditionalPropertiesTracker::setCurrent($strictAdditionalPropertiesTracker);
        SdkExerciseCoverageTracker::setCurrent($sdkExerciseCoverageTracker);
        SchemaBranchTracker::setCurrent($schemaBranchTracker);
        // Issue #742: opt-in, so a run that did not ask walks no bodies.
        $schemaBranchTracker->setRecording(self::resolveBooleanFlag($parameters, 'schema_branches', false));
        // Issue #1014: opt-in, so a run that did not ask computes no digest.
        $specDigest = self::resolveBooleanFlag($parameters, 'spec_digest', false);

        $child['trafficDir'] = self::installTrafficRecorder($parameters);
        // Issue #1015: opt-in. Installed only when on, so a run that did not
        // ask leaves the slot empty and registers no per-test subscribers.
        $testIndexTracker->setRecording(self::resolveBooleanFlag($parameters, 'test_index', false));
        if ($testIndexTracker->isRecording()) {
            TestIndexTracker::setCurrent($testIndexTracker);
        }

        // Issue #224: schema under-description detection mode is read from
        // phpunit.xml here so a misspelled `strict_required=` value
        // hard-fails bootstrap before any subscriber wiring.
        $strictRequiredMode = self::resolveMode(
            $parameters,
            'strict_required',
            StrictRequiredMode::fromConfigValue(...),
            StrictRequiredMode::Off,
            'off, warn, fail',
            '[OpenAPI Strict Required]',
            Diagnostics::appendGithubStepSummaryStrictRequiredBlock(...),
            $githubSummaryPath,
        );

        // Issue #228: per-call strict_required mode. Independent of the
        // run-level parameter above — both gates can be wired in the same
        // run. Resolve first so an invalid value FATAL-throws BEFORE we
        // touch the checker state; reset then runs only on the happy path
        // and on test seams where setupExtension() is invoked multiple
        // times in one PHP process. The follow-up `configure()` overwrites
        // unconditionally, so the reset matters specifically for the
        // failed-resolve early-return path (where configure never runs)
        // and for repeated bootstrap calls.
        $strictRequiredPerCallMode = self::resolveMode(
            $parameters,
            'strict_required_per_call',
            StrictRequiredPerCallMode::fromConfigValue(...),
            StrictRequiredPerCallMode::Off,
            'off, warn',
            '[OpenAPI Strict Required per-call]',
            Diagnostics::appendGithubStepSummaryStrictRequiredBlock(...),
            $githubSummaryPath,
        );
        StrictRequiredPerCallChecker::reset();
        StrictRequiredPerCallChecker::configure($strictRequiredPerCallMode);
        if ($strictRequiredPerCallMode !== StrictRequiredPerCallMode::Off) {
            $child['strictRequiredPerCall'] = $strictRequiredPerCallMode->value;
        }

        $strictAdditionalPropertiesMode = self::resolveMode(
            $parameters,
            'strict_additional_properties',
            StrictAdditionalPropertiesMode::fromConfigValue(...),
            StrictAdditionalPropertiesMode::Off,
            'off, warn, fail',
            '[OpenAPI Strict Additional Properties]',
            Diagnostics::appendGithubStepSummaryStrictAdditionalPropertiesBlock(...),
            $githubSummaryPath,
        );
        $strictAdditionalPropertiesPerCallMode = self::resolveMode(
            $parameters,
            'strict_additional_properties_per_call',
            StrictAdditionalPropertiesPerCallMode::fromConfigValue(...),
            StrictAdditionalPropertiesPerCallMode::Off,
            'off, warn',
            '[OpenAPI Strict Additional Properties per-call]',
            Diagnostics::appendGithubStepSummaryStrictAdditionalPropertiesBlock(...),
            $githubSummaryPath,
        );
        StrictAdditionalPropertiesPerCallChecker::reset();
        StrictAdditionalPropertiesPerCallChecker::configure($strictAdditionalPropertiesPerCallMode);
        if ($strictAdditionalPropertiesPerCallMode !== StrictAdditionalPropertiesPerCallMode::Off) {
            $child['strictAdditionalPropertiesPerCall'] = $strictAdditionalPropertiesPerCallMode->value;
        }

        // Skip the per-response body walk and inspection when both modes are
        // off. A parallel worker follows the same rule (issue #725): it then
        // leaves the half out of its sidecar, and a merge step asked to gate
        // through `--strict-*` alone reports the workers that did not record.
        $strictRequiredTracker->setRecording(
            $strictRequiredMode->isEnabled() ||
            $strictRequiredPerCallMode !== StrictRequiredPerCallMode::Off,
        );
        $strictAdditionalPropertiesTracker->setRecording(
            $strictAdditionalPropertiesMode !== StrictAdditionalPropertiesMode::Off ||
            $strictAdditionalPropertiesPerCallMode !== StrictAdditionalPropertiesPerCallMode::Off,
        );

        // Issue #262: discriminator.mapping enforcement gate. Default ON —
        // enforcement is the correct contract-testing behaviour; `value="false"`
        // (or `0` / `no`) is the escape hatch for specs that rely on the loose
        // union semantics. resolveBooleanFlag reads the `enforce_discriminator`
        // parameter (absent → the default), and configure() overwrites
        // unconditionally so a process reused across bootstraps reflects the
        // current run.
        $enforceDiscriminator = self::resolveBooleanFlag($parameters, 'enforce_discriminator', true);
        DiscriminatorEnforcement::configure($enforceDiscriminator);
        $child['discriminator'] = $enforceDiscriminator ? null : false;

        // Issue #445: scheme-scoped acknowledgement of unvalidatable security
        // schemes. Comma-separated `components.securitySchemes` names; absent
        // parameter resets the registry so a process reused across bootstraps
        // reflects the current run. Rot checks (unknown / validatable names)
        // live in SecurityValidator, next to the warning they guard.
        $acknowledgedSchemes = [];
        if ($parameters->has('acknowledged_unvalidatable_schemes')) {
            $acknowledgedSchemes = array_values(array_filter(
                $parameters->strings('acknowledged_unvalidatable_schemes'),
                static fn(string $name): bool => $name !== '',
            ));
        }
        AcknowledgedSecuritySchemes::configure($acknowledgedSchemes);
        $child['acknowledgedSchemes'] = $acknowledgedSchemes === [] ? null : $acknowledgedSchemes;

        // Issue #502 (additive half): validation-policy defaults that
        // previously existed only as Laravel config keys, so a plain PHPUnit
        // suite can set them at all. Resolve first so a bad value FATALs
        // before any state mutation; configure() overwrites unconditionally,
        // so absent parameters reset a process reused across bootstraps.
        // The validators read these only when a constructor argument is
        // omitted — framework adapters pass explicit arguments and keep
        // their own configuration surfaces.
        $maxErrors = self::resolveMaxErrorsParameter($parameters);
        $skipResponseCodes = self::resolveStatusCodeListParameter($parameters, 'skip_response_codes');
        $skipRequestValidationResponseCodes = self::resolveStatusCodeListParameter(
            $parameters,
            'skip_request_validation_response_codes',
        );
        $defaultSpec = null;
        if ($parameters->has('default_spec') && trim($parameters->get('default_spec')) !== '') {
            $defaultSpec = trim($parameters->get('default_spec'));
        }
        ValidationPolicyDefaults::configure(
            maxErrors: $maxErrors,
            skipResponseCodes: $skipResponseCodes,
            skipRequestValidationResponseCodes: $skipRequestValidationResponseCodes,
            defaultSpec: $defaultSpec,
        );
        $redactNames = $parameters->has('redact_names') ? $parameters->strings('redact_names') : null;
        ValidationPolicyDefaults::configureRedactNames($redactNames);
        $fuzzCacheMemory = $parameters->has('fuzz_cache_memory_mb') ? (int) $parameters->get('fuzz_cache_memory_mb') : null;
        SchemaValueValidator::configureCacheMemory($fuzzCacheMemory);
        $schemaCacheKb = $parameters->has('schema_cache_kb') ? (int) $parameters->get('schema_cache_kb') : null;
        SchemaValidatorRunner::configureSharedBudget($schemaCacheKb);
        $policy = [
            'maxErrors' => $maxErrors,
            'skipResponseCodes' => $skipResponseCodes,
            'skipRequestValidationResponseCodes' => $skipRequestValidationResponseCodes,
            'defaultSpec' => $defaultSpec,
        ];
        $child['policy'] = array_filter($policy, static fn(mixed $value): bool => $value !== null) === [] ? null : $policy;
        $child['redactNames'] = $redactNames;
        $child['fuzzCacheMemory'] = $fuzzCacheMemory;
        $child['schemaCacheKb'] = $schemaCacheKb;
        $child['recording'] = [
            $strictRequiredTracker->isRecording(),
            $strictAdditionalPropertiesTracker->isRecording(),
            $schemaBranchTracker->isRecording(),
            $testIndexTracker->isRecording(),
        ];

        // Issue #865: unique per run, so a nested or concurrent run never
        // reads another's children. The child creates it (0700) on write.
        $childSidecarDir = sys_get_temp_dir() . '/gesso-child-' . getmypid() . '-' . bin2hex(random_bytes(6));
        $child['dir'] = $childSidecarDir;
        putenv(self::CHILD_PROCESS_ENV . '=' . json_encode(
            array_filter($child, static fn(mixed $value): bool => $value !== null),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));

        if ($facade === null) {
            return;
        }

        // A partial run evaluates only the additional-properties check, in parallel or not.
        $full = $partialRun === null;
        self::notePendingParallelGates(array_keys(array_filter([
            'coverage.min_coverage' => $full && ($minEndpointCoverage !== null || $minResponseCoverage !== null ||
                $minSdkExerciseCoverage !== null || $minConstrainedResponseCoverage !== null),
            'strict.required.run' => $full && $strictRequiredMode->isEnabled(),
            'strict.additional_properties.run' => $strictAdditionalPropertiesMode !== StrictAdditionalPropertiesMode::Off,
            'baseline.coverage' => $full && $coverageBaseline !== null,
            'baseline_stale.violations' => $full && ViolationBaselineEnforcer::current() !== null && $baselineStaleMode === BaselineStaleMode::Fail,
        ])), $full, $generationRequested, $parameters->configFile);

        // Issue #402: on enforcement runs, verify that every planned test
        // finished with no defects — the stale gate must not report unhit
        // entries as removable when later assertions never ran (truncated
        // --stop-on-* runs, hook failures, failed/skipped tests).
        //
        // Issue #481: the coverage baseline needs the same proof for the
        // opposite reason — a test that never reached its contract assertion
        // leaves its responses uncovered, which would be reported as a
        // regression on top of the failure the user is already looking at.
        //
        // Issue #858: violation generation needs it to see process-isolated
        // tests, whose violations never reach this process's collector.
        //
        // Issue #598: Pest's parallel runner seals PHPUnit's event facade
        // before paratest's SuiteLoader bootstraps extensions in the
        // orchestrator, so both registrations below throw there. That process
        // runs no tests; workers register normally and write sidecars. Any
        // other sealed context is rethrown and stays a PHPUnit warning.
        try {
            $baselineCompletionTracer = null;
            if (ViolationBaselineEnforcer::current() !== null || $baselineGeneratePath !== null || $coverageBaseline !== null) {
                $baselineCompletionTracer = new TestRunCompletionTracer();
                $facade->registerTracer($baselineCompletionTracer);
            }
            if ($testIndexTracker->isRecording()) {
                $facade->registerSubscribers(...TestIndexSubscribers::for($testIndexTracker));
            }

            $facade->registerSubscriber(new CoverageReportSubscriber(
                specs: $specs,
                outputFile: $outputFile,
                consoleOutput: $consoleOutput,
                githubSummaryPath: $githubSummaryPath,
                coverageTracker: $coverageTracker,
                strictRequiredTracker: $strictRequiredTracker,
                sidecarDir: $sidecarDir,
                minEndpointCoverage: $minEndpointCoverage,
                minResponseCoverage: $minResponseCoverage,
                minSdkExerciseCoverage: $minSdkExerciseCoverage,
                minCoverageStrict: $minCoverageStrict,
                junitOutput: $junitOutput,
                jsonOutput: $jsonOutput,
                htmlOutput: $htmlOutput,
                partialRun: $partialRun,
                strictRequiredMode: $strictRequiredMode,
                strictAdditionalPropertiesTracker: $strictAdditionalPropertiesTracker,
                strictAdditionalPropertiesMode: $strictAdditionalPropertiesMode,
                sdkExerciseCoverageTracker: $sdkExerciseCoverageTracker,
                baselineGeneratePath: $baselineGeneratePath,
                baselineStaleMode: $baselineStaleMode,
                baselineCompletionTracer: $baselineCompletionTracer,
                coverageBaseline: $coverageBaseline,
                coverageBaselineGeneratePath: $coverageBaselineGeneratePath,
                coverageBaselineStaleMode: $coverageBaselineStaleMode,
                namedShardPartialRun: $namedShardPartialRun,
                schemaBranchTracker: $schemaBranchTracker,
                testIndexTracker: $testIndexTracker,
                phpunitPrintsJson: $phpunitPrintsJson,
                minConstrainedResponseCoverage: $minConstrainedResponseCoverage,
                specDigest: $specDigest,
                childSidecarDir: $childSidecarDir,
            ));
        } catch (EventFacadeIsSealedException $e) {
            if (!self::isPestParallelOrchestrator()) {
                throw $e;
            }

            Diagnostics::stderr(
                '[Gesso] NOTE: PHPUnit\'s event facade was already sealed when OpenApiCoverageExtension bootstrapped in the Pest --parallel orchestrator,'
                . " so this process registers no coverage subscriber. It runs no tests; worker sidecars and `gesso coverage:merge` are unaffected.\n",
            );
        }
    }

    /**
     * Issue #865: in a fresh child process every switch starts at its
     * default, so only the settings the parent changed are applied, and a
     * class is touched only when its setting is not the default.
     *
     * @param array<string, mixed> $settings from {@see setupExtension()}
     */
    private static function applyChildSettings(array $settings): void
    {
        RunState::slots()->childDiagnostics = [];
        if (isset($settings['basePath']) || isset($settings['stripPrefixes'])) {
            self::configureSpecLoader($settings['basePath'] ?? null, $settings['stripPrefixes'] ?? null);
        }
        if (isset($settings['validationOutput'])) {
            ValidationOutput::use(ValidationOutputFormat::from($settings['validationOutput']));
        }
        if (isset($settings['baselineFile'])) {
            $path = $settings['baselineFile'];
            ViolationBaselineEnforcer::setCurrent(new ViolationBaselineEnforcer(static fn(): ViolationBaseline => ViolationBaselineFile::read($path)));
        } elseif (isset($settings['baselineGenerate'])) {
            ViolationBaselineCollector::setCurrent(new ViolationBaselineCollector());
        }
        [$strictRequired, $strictAdditionalProperties, $schemaBranches, $testIndex] = $settings['recording'];
        StrictRequiredTracker::current()->setRecording($strictRequired);
        StrictAdditionalPropertiesTracker::current()->setRecording($strictAdditionalProperties);
        if ($schemaBranches) {
            SchemaBranchTracker::current()->setRecording(true);
        }
        if ($testIndex) {
            TestIndexTracker::current()->setRecording(true);
        }
        if (isset($settings['strictRequiredPerCall'])) {
            StrictRequiredPerCallChecker::configure(StrictRequiredPerCallMode::from($settings['strictRequiredPerCall']));
        }
        if (isset($settings['strictAdditionalPropertiesPerCall'])) {
            StrictAdditionalPropertiesPerCallChecker::configure(StrictAdditionalPropertiesPerCallMode::from($settings['strictAdditionalPropertiesPerCall']));
        }
        if (isset($settings['discriminator'])) {
            DiscriminatorEnforcement::configure(false);
        }
        if (isset($settings['acknowledgedSchemes'])) {
            AcknowledgedSecuritySchemes::configure($settings['acknowledgedSchemes']);
        }
        if (isset($settings['policy'])) {
            ValidationPolicyDefaults::configure(...$settings['policy']);
        }
        if (isset($settings['redactNames'])) {
            ValidationPolicyDefaults::configureRedactNames($settings['redactNames']);
        }
        if (isset($settings['fuzzCacheMemory'])) {
            SchemaValueValidator::configureCacheMemory($settings['fuzzCacheMemory']);
        }
        if (isset($settings['schemaCacheKb'])) {
            SchemaValidatorRunner::configureSharedBudget($settings['schemaCacheKb']);
        }
        if (isset($settings['yamlCache'])) {
            YamlDocumentCache::useDirectory($settings['yamlCache']);
        }
        // The parent created the directory; each process writes its own file.
        if (isset($settings['trafficDir'])) {
            TrafficRecorder::setCurrent(new TrafficRecorder($settings['trafficDir']));
        }
    }

    /**
     * Replace only the base path and (when declared) the prefixes, so a
     * bootstrap's HTTP client, host allowlist, and remote specs survive.
     *
     * @param null|list<string> $stripPrefixes
     */
    private static function configureSpecLoader(?string $basePath, ?array $stripPrefixes): void
    {
        if ($basePath !== null) {
            OpenApiSpecLoader::configure(...[
                ...OpenApiSpecLoader::exportConfiguration() ?? [],
                'basePath' => $basePath,
                'stripPrefixes' => $stripPrefixes ?? OpenApiSpecLoader::getStripPrefixes(),
            ]);
        } elseif ($stripPrefixes !== null) {
            OpenApiSpecLoader::setStripPrefixes($stripPrefixes);
        }
    }

    /**
     * Positive evidence for the #598 orchestrator: Pest's own parallel switch
     * and paratest's SuiteLoader bootstrapping this extension right now. The
     * stack check excludes Pest's sequential fallback (e.g. `--parallel
     * --retry`), which keeps the flag but never goes through SuiteLoader.
     */
    private static function isPestParallelOrchestrator(): bool
    {
        $argv = $_SERVER['argv'] ?? [];
        if (!is_array($argv)) {
            return false;
        }

        // Mirrors `Pest\Plugins\Parallel::isEnabled()`, i.e. Symfony's
        // `ArgvInput::hasParameterOption()` for `--parallel` and `-p`: the
        // long flag may carry `=value`, and any token starting with `-p`
        // counts (`-p2`, `-p=4`). argv[0] is the script, not a token.
        $parallel = false;
        foreach (array_slice($argv, 1) as $token) {
            if (is_string($token) && ($token === '--parallel' || str_starts_with($token, '--parallel=') || str_starts_with($token, '-p'))) {
                $parallel = true;

                break;
            }
        }

        return $parallel && self::isBootstrappedByParatest();
    }

    /**
     * Issue #1207: no process of a parallel run evaluates a coverage gate, so
     * the one that starts the workers says which ones wait for the merge. It
     * does so at shutdown, below the test result, and leaves the exit code
     * alone: CI runs the merge as its own step. A named shard is one part of a
     * merge that its workflow already has.
     *
     * @param list<string> $gates `gesso.php` keys
     */
    private static function notePendingParallelGates(array $gates, bool $full, bool $generating, ?string $configFile): void
    {
        if ($gates === [] || trim((string) getenv('GESSO_SIDECAR_TOKEN')) !== '' || !self::isBootstrappedByParatest()) {
            return;
        }

        // Without --config the merge reads ./gesso.php, which may not be the file of this run.
        $config = $configFile === null || realpath($configFile) === realpath(GessoConfig::FILENAME)
            ? ''
            : ' --config=' . escapeshellarg($configFile);
        // The merge of a generating run has to generate too, or it refuses the staged baseline.
        $environment = $generating ? 'GESSO_BASELINE_GENERATE=1 ' : '';
        // Merging a partial run would hold a part of the suite to the threshold of the whole.
        $action = $full
            ? "Run `{$environment}vendor/bin/gesso coverage:merge{$config}` to get the coverage report and the result."
            : 'Run the same selection without the parallel option to evaluate it.';
        register_shutdown_function(static function () use ($gates, $action): void {
            Diagnostics::stderr(sprintf("[Gesso] NOTE: this parallel run did not evaluate %s. %s\n", implode(', ', $gates), $action));
        });
    }

    /** Whether paratest's SuiteLoader, which runs only in the process that starts the workers, is on the stack. */
    private static function isBootstrappedByParatest(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === 'ParaTest\WrapperRunner\SuiteLoader') {
                return true;
            }
        }

        return false;
    }

    /**
     * Issue #779: `traffic_dir` turns on traffic recording. Like a failed
     * sidecar write, a directory that cannot be used is a warning, not a
     * failed run: recording feeds a later check, not this one. Returns the
     * directory, for process-isolated tests' child processes (issue #865).
     */
    private static function installTrafficRecorder(ExtensionParameters $parameters): ?string
    {
        // Not TrafficRecorder::resetCurrent(): a run without traffic_dir must not load the recorder class.
        RunState::slots()->traffic = null;
        if (!$parameters->has('traffic_dir') || trim($parameters->get('traffic_dir')) === '') {
            return null;
        }
        $dir = $parameters->get('traffic_dir');
        if (!str_starts_with($dir, '/')) {
            $dir = getcwd() . '/' . $dir;
        }

        try {
            $dir = CoverageSidecarWriter::ensureDir($dir, 'traffic dir');
        } catch (RuntimeException $e) {
            Diagnostics::stderr("[Gesso] WARNING: traffic recording is off: {$e->getMessage()}\n");

            return null;
        }
        TrafficRecorder::setCurrent(new TrafficRecorder($dir));

        return $dir;
    }

    /**
     * Read a baseline path parameter, resolving a relative value against the
     * working directory. Empty values are treated as "not configured" so a
     * blank `value=""` does not point the baseline at the cwd itself.
     */
    private static function resolveBaselineFileParameter(
        ExtensionParameters $parameters,
        string $name,
    ): ?string {
        if (!$parameters->has($name) || trim($parameters->get($name)) === '') {
            return null;
        }

        $path = trim($parameters->get($name));

        return str_starts_with($path, '/') ? $path : getcwd() . '/' . $path;
    }

    /**
     * Issue #661: the enum binding baseline is checked by the enum drift
     * scan, so it needs the scan on, and it must not share a file with
     * another baseline (a generation run would overwrite one with the other).
     */
    private static function guardEnumBindingBaselineFile(
        ExtensionParameters $parameters,
        string $path,
        ?string $violationsFile,
        ?string $coverageFile,
    ): void {
        $reason = null;
        if (!self::resolveBooleanFlag($parameters, 'enum_drift_enabled', false)) {
            $reason = 'baseline.enum_bindings is set but enum_drift.enabled is false. The enum binding baseline is checked by the enum drift scan; '
                . 'set `enum_drift.enabled` to true or remove `baseline.enum_bindings` in gesso.php.';
        } elseif ($path === $violationsFile || $path === $coverageFile) {
            $reason = sprintf(
                'baseline.enum_bindings and baseline.%s both point at %s. Each baseline needs its own file; change one of them in gesso.php.',
                $path === $violationsFile ? 'violations' : 'coverage',
                $path,
            );
        }

        if ($reason !== null) {
            Diagnostics::stderr('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " {$reason}\n");

            throw new InvalidBaselineConfigurationException($reason);
        }
    }

    /**
     * Issue #481: enforcement counterpart of the violation baseline's
     * bootstrap read. A typo'd path or a corrupted file must not silently
     * disable the gate.
     */
    private static function readCoverageBaseline(string $path): CoverageBaseline
    {
        try {
            return CoverageBaselineFile::read($path);
        } catch (InvalidArgumentException $e) {
            Diagnostics::stderr(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO010') . " baseline.coverage could not be loaded: {$e->getMessage()}\n"
                . "  Action: generate it with `GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit`, fix the path, or remove `baseline.coverage` from gesso.php.\n",
            );

            throw new InvalidBaselineConfigurationException(
                'baseline.coverage could not be loaded: ' . $e->getMessage(),
                previous: $e,
            );
        }
    }

    /**
     * Issue #402 / #481 / #661: read a `*_stale` parameter. Missing and empty
     * values resolve to {@see BaselineStaleMode::Note}; unrecognised values
     * and a stale mode without its baseline file (nothing to evaluate
     * staleness against) are FATAL — silently dropping the parameter would
     * defeat the opt-in fail-loud policy this extension enforces.
     *
     * @param string $kind the shared `baseline.*` / `baseline_stale.*` key, e.g. `coverage`
     */
    private static function resolveBaselineStaleMode(
        ExtensionParameters $parameters,
        string $name,
        string $kind,
        bool $hasBaselineFile,
    ): BaselineStaleMode {
        if (!$parameters->has($name)) {
            return BaselineStaleMode::Note;
        }

        if (!$hasBaselineFile) {
            $reason = sprintf(
                'baseline_stale.%s is set but no `baseline.%s` is configured. '
                . 'Stale evaluation needs a baseline to compare against; set `baseline.%s` or remove `baseline_stale.%s` in gesso.php.',
                $kind,
                $kind,
                $kind,
                $kind,
            );
            Diagnostics::stderr('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " {$reason}\n");

            throw new InvalidBaselineConfigurationException($reason);
        }

        $raw = $parameters->get($name);

        try {
            return BaselineStaleMode::fromConfigValue($raw);
        } catch (InvalidArgumentException $e) {
            Diagnostics::stderr('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " {$e->getMessage()}\n");

            throw new InvalidBaselineConfigurationException($e->getMessage(), previous: $e);
        }
    }

    /**
     * Issue #221: read PHPUnit's selection signals off the
     * {@see Configuration} object so the subscriber can skip persistent
     * writes on partial runs. The signal set, rationale, and why the
     * `TestSuite\Filtered` event is not used are documented on
     * {@see PartialRunDecision} — keeping that explanation in one place.
     *
     * Issue #236: the `default_testsuite_as_full` xml parameter is forwarded
     * here together with `Configuration::defaultTestSuite()` so the
     * `defaultTestSuite`-resolved `includeTestSuites` payload can be treated
     * as a canonical full run when the user opts in.
     *
     * Issue #740: `$ignoreTestSuites` drops the `--testsuite` /
     * `--exclude-testsuite` signals — the documented sharding axis of
     * named shards — and keeps every other one.
     */
    private static function detectPartialRun(
        Configuration $configuration,
        ExtensionParameters $parameters,
        bool $ignoreTestSuites = false,
    ): ?PartialRunDecision {
        $treatDefaultAsFull = self::resolveBooleanFlag($parameters, 'default_testsuite_as_full', false);

        return PartialRunDecision::fromSignals(
            hasCliArguments: $configuration->hasCliArguments(),
            hasFilter: $configuration->hasFilter(),
            hasExcludeFilter: $configuration->hasExcludeFilter(),
            hasGroups: $configuration->hasGroups(),
            hasExcludeGroups: $configuration->hasExcludeGroups(),
            includeTestSuites: $ignoreTestSuites ? [] : self::readTestSuiteList($configuration, 'includeTestSuites', 'includeTestSuite'),
            excludeTestSuites: $ignoreTestSuites ? [] : self::readTestSuiteList($configuration, 'excludeTestSuites', 'excludeTestSuite'),
            hasTestsCovering: $configuration->hasTestsCovering(),
            hasTestsUsing: $configuration->hasTestsUsing(),
            hasTestsRequiringPhpExtension: $configuration->hasTestsRequiringPhpExtension(),
            // Read once, so the inert opt-in warning is not repeated.
            defaultTestSuite: $ignoreTestSuites ? null : self::readDefaultTestSuite($configuration, warnOnInertOptIn: $treatDefaultAsFull),
            treatDefaultTestSuiteAsFull: $treatDefaultAsFull,
            hasTestFilesFile: self::readOptionalFlag($configuration, 'hasTestFilesFile'),
            hasTestIdFilter: self::readOptionalFlag($configuration, 'hasTestIdFilter'),
            hasTestIdFilterFile: self::readOptionalFlag($configuration, 'hasTestIdFilterFile'),
        );
    }

    /**
     * A getter that only some supported PHPUnit versions have (issue #740:
     * the PHPUnit 13 test-file and test-id selections; issue #890: PHPUnit
     * 13.5's `outputIsJson()`). Called
     * dynamically for the same reason as {@see readTestSuiteList()}.
     */
    private static function readOptionalFlag(Configuration $configuration, string $method): bool
    {
        return method_exists($configuration, $method) && $configuration->{$method}() === true;
    }

    /**
     * Cross-version reader for the `--testsuite` / `--exclude-testsuite`
     * selection. PHPUnit 13 exposes only the plural array form, PHPUnit
     * 11 exposes only the singular comma-joined string form, and
     * PHPUnit 12 happens to ship both — so picking one at compile time
     * would break the matrix CI (PHP 8.3/8.4/8.5 × PHPUnit 12/13).
     * The dynamic method call also avoids a static analysis error on
     * whichever PHPUnit version PHPStan is resolving against locally.
     *
     * @return list<non-empty-string>
     */
    private static function readTestSuiteList(
        Configuration $configuration,
        string $pluralMethod,
        string $singularMethod,
    ): array {
        // Dynamic method calls deliberately bypass PHPStan's static
        // resolution against whichever PHPUnit version it happens to be
        // analysing locally. We narrow the `mixed` result back to
        // `list<non-empty-string>` via runtime checks rather than `@var`
        // (the project's PHPStan policy forbids `@var` type overrides).
        if (method_exists($configuration, $pluralMethod)) {
            $plural = $configuration->{$pluralMethod}();

            return self::coerceToNonEmptyStringList($plural);
        }

        $singular = $configuration->{$singularMethod}();
        if (!is_string($singular) || $singular === '') {
            return [];
        }

        return self::coerceToNonEmptyStringList(explode(',', $singular));
    }

    /**
     * Filter an arbitrary value down to `list<non-empty-string>` for
     * `readTestSuiteList()`. Defensive: PHPUnit's contracts already
     * guarantee strings, but funneling the result through a single
     * narrowing helper keeps PHPStan happy without resorting to `@var`.
     *
     * @return list<non-empty-string>
     */
    private static function coerceToNonEmptyStringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $list = [];
        foreach ($value as $entry) {
            if (is_string($entry) && $entry !== '') {
                $list[] = $entry;
            }
        }

        return $list;
    }

    /**
     * Read the `defaultTestSuite` xml attribute via PHPUnit's
     * {@see Configuration} accessors. Both `hasDefaultTestSuite()` and
     * `defaultTestSuite()` exists on PHPUnit 12/13, so a direct call is
     * safe across the CI matrix (unlike {@see readTestSuiteList()}, which
     * needs the dynamic dispatch because PHPUnit 13 dropped the singular
     * `includeTestSuite()` accessor). The `hasDefaultTestSuite()` guard is
     * mandatory: `defaultTestSuite()` throws `NoDefaultTestSuiteException`
     * when the xml attribute is absent.
     *
     * `$warnOnInertOptIn` surfaces the two misconfigurations that make
     * `default_testsuite_as_full=true` a silent no-op: (1) the user opted
     * in but never set `<phpunit defaultTestSuite="...">`, and (2) the
     * attribute is present but empty. The WARN is gated on the opt-in
     * itself so it never fires for callers that did not request the
     * neutralisation (the same path the rest of the extension uses).
     */
    private static function readDefaultTestSuite(
        Configuration $configuration,
        bool $warnOnInertOptIn,
    ): ?string {
        if (!$configuration->hasDefaultTestSuite()) {
            if ($warnOnInertOptIn) {
                Diagnostics::stderr(
                    '[OpenAPI Coverage] WARNING: phpunit.default_testsuite_as_full=true but phpunit.xml does not declare '
                    . 'a `defaultTestSuite` attribute on <phpunit>. The opt-in will be inert; partial-run '
                    . 'detection remains active. Either set `defaultTestSuite="..."` on <phpunit> or remove '
                    . "`phpunit.default_testsuite_as_full` from gesso.php.\n",
                );
            }

            return null;
        }

        // PHPUnit 13.2.6 documents defaultTestSuite() as non-empty-string,
        // but an XML `defaultTestSuite=""` attribute still reaches this code
        // as '' at runtime (pinned by OpenApiCoverageExtensionBootstrapTest),
        // and PHPUnit 12 does not carry the narrowed PHPDoc at all. Widen the
        // type locally so the guard below stays analyzable on every PHPUnit
        // version in the support matrix.
        /** @var string $value */
        $value = $configuration->defaultTestSuite();

        if ($value === '') {
            if ($warnOnInertOptIn) {
                Diagnostics::stderr(
                    '[OpenAPI Coverage] WARNING: phpunit.default_testsuite_as_full=true but phpunit.xml declares an '
                    . 'empty `defaultTestSuite=""` attribute. The opt-in cannot match an empty default and '
                    . "will be inert. Set a non-empty `defaultTestSuite` or remove `phpunit.default_testsuite_as_full` from gesso.php.\n",
                );
            }

            return null;
        }

        return $value;
    }

    /**
     * Generic helper for output-file-path parameters (`junit_output`,
     * `json_output`, `html_output`). Empty or whitespace-only
     * values are FATAL — silently dropping the parameter would defeat the
     * fail-loud-on-misconfiguration policy this extension enforces. Parent
     * directory writability is checked here so misconfigurations surface at
     * bootstrap rather than as a runtime WARN after tests ran.
     *
     * A missing parent directory is not treated as a misconfiguration (issue
     * #448): the conventional target is a gitignored build directory that
     * does not exist on a fresh clone or CI runner, so bootstrap creates it
     * recursively. Only a failed creation (permissions, a file occupying the
     * path, a read-only mount) or an existing-but-unwritable directory stays
     * FATAL.
     *
     * Note the bootstrap-vs-runtime severity asymmetry: the parent-dir check
     * here hard-fails the run, but a `dirname()` that disappears mid-run will
     * trip the dispatch loop's existing `file_put_contents() === false` branch,
     * which only emits a WARN in subscriber mode (FATAL+exit in the merge CLI).
     * Don't read "validated at bootstrap" as "guaranteed at write".
     *
     * Returns the absolutised path or `null` when the parameter is absent.
     */
    private static function resolveOutputPathParameter(
        ExtensionParameters $parameters,
        string $name,
        ?string $githubSummaryPath,
    ): ?string {
        if (!$parameters->has($name)) {
            return null;
        }

        $raw = trim($parameters->get($name));
        if ($raw === '') {
            $reason = sprintf(
                '%s is set but empty. Either provide an output file path or remove the parameter.',
                $name,
            );
            Diagnostics::stderr('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO901') . " {$reason}\n");
            Diagnostics::appendGithubStepSummaryFatalSpecBlock($githubSummaryPath, $name, FailureCatalogue::tag('GSO901') . ' ' . $reason);

            throw new InvalidCoverageOutputPathException($name, $reason);
        }

        if (!str_starts_with($raw, '/')) {
            $raw = getcwd() . '/' . $raw;
        }

        // Single emission site on purpose: the identity-neutral
        // "[OpenAPI Coverage]" diagnostic category is frozen at its v1.9
        // shape (see DiagnosticPrefixesBaselineTest), so both failure
        // branches share one prefixed literal.
        $parentDir = dirname($raw);
        $reason = null;
        if (!is_dir($parentDir) && !@mkdir($parentDir, 0o777, true) && !is_dir($parentDir)) {
            $reason = sprintf(
                '%s=%s: parent directory %s does not exist and could not be created. '
                . 'Create it manually or point the setting at a writable location.',
                ConfigurationBridge::PHPUNIT[$name][0],
                $raw,
                $parentDir,
            );
        } elseif (!is_writable($parentDir)) {
            $reason = sprintf(
                '%s=%s: parent directory %s is not writable. '
                . 'Fix its permissions or point the setting at a writable location.',
                ConfigurationBridge::PHPUNIT[$name][0],
                $raw,
                $parentDir,
            );
        }

        if ($reason !== null) {
            Diagnostics::stderr('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO010') . " {$reason}\n");
            Diagnostics::appendGithubStepSummaryFatalSpecBlock($githubSummaryPath, $name, FailureCatalogue::tag('GSO010') . ' ' . $reason);

            throw new InvalidCoverageOutputPathException($name, $reason);
        }

        return $raw;
    }

    /**
     * Read a percentage parameter (`min_endpoint_coverage` /
     * `min_response_coverage` / `min_sdk_exercise_coverage` /
     * `min_constrained_response_coverage`) from
     * `phpunit.xml`. Mirrors the merge CLI's
     * resolveThreshold():
     *  - non-strict (warn-only): bad values become a `WARNING` and the gate
     *    is dropped so a misconfigured XML attribute surfaces in the log
     *    without breaking warn-only users.
     *  - strict:                 bad values become a `FATAL` and we throw
     *    {@see InvalidThresholdConfigurationException}, which `bootstrap()`
     *    catches and converts to `exit(1)`. A CI that opted into fail-fast
     *    must not silently lose its gate to a typo (issue #135 review C1).
     */
    private static function resolveThresholdParameter(
        ExtensionParameters $parameters,
        string $name,
        bool $strict,
    ): ?float {
        if (!$parameters->has($name)) {
            return null;
        }
        $raw = trim($parameters->get($name));
        if ($raw === '') {
            return null;
        }
        $parsed = CoverageThresholdEvaluator::parseThreshold($name, $raw);
        if (is_string($parsed)) {
            self::reportInvalidThreshold($name, $parsed, $strict);

            return null;
        }

        return $parsed;
    }

    /**
     * Emit a FATAL/WARNING line per `$strict`, then either drop the gate
     * (warn-only) or throw to short-circuit bootstrap with exit(1) (strict).
     * Suffix is identical for both branches so log greps match either way.
     */
    private static function reportInvalidThreshold(string $name, string $detail, bool $strict): void
    {
        $severity = $strict ? 'FATAL' : 'WARNING';
        $message = sprintf('%s; skipping threshold gate.', $detail);
        Diagnostics::stderr(sprintf("[OpenAPI Coverage] %s: %s %s\n", $severity, FailureCatalogue::tag('GSO901'), $message));

        if ($strict) {
            throw new InvalidThresholdConfigurationException($name, $message);
        }
    }

    /**
     * Only explicit falsey strings disable a flag; the empty value (the
     * `<parameter name="..." />` shorthand) counts as set, so the XML side
     * agrees with the merge CLI's no-value `--min-coverage-strict`.
     */
    private static function resolveBooleanFlag(
        ExtensionParameters $parameters,
        string $name,
        bool $default,
    ): bool {
        if (!$parameters->has($name)) {
            return $default;
        }
        $raw = trim($parameters->get($name));

        return ArgvParser::bool($raw);
    }

    /**
     * Issue #502 (additive half): read the `max_errors` parameter. Missing
     * and empty values resolve to null (unconfigured — the validators keep
     * their built-in default of 20); anything but a non-negative integer is
     * FATAL. `0` means unlimited, matching the validator constructors.
     */
    private static function resolveMaxErrorsParameter(ExtensionParameters $parameters): ?int
    {
        if (!$parameters->has('max_errors')) {
            return null;
        }

        $raw = trim($parameters->get('max_errors'));
        if ($raw === '') {
            return null;
        }

        if (!ctype_digit($raw)) {
            $reason = "Invalid max_errors parameter '{$raw}'. Expected a non-negative integer (0 = unlimited).";
            Diagnostics::stderr('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " {$reason}\n");

            throw new InvalidValidationPolicyConfigurationException($reason);
        }

        return (int) $raw;
    }

    /**
     * Issue #502 (additive half): read a comma-separated status-code pattern
     * list (`skip_response_codes` / `skip_request_validation_response_codes`).
     * A missing parameter resolves to null (unconfigured — the validators
     * keep their built-in defaults); an explicitly empty value resolves to
     * `[]`, the Laravel config's "no skip patterns" (for
     * `skip_response_codes` that turns 5xx body validation on). Blank
     * entries and malformed regex patterns are FATAL at bootstrap — the
     * throwaway {@see StatusCodePatternSet} runs the same validation the
     * validators would, so a typo'd pattern cannot surface later as a
     * constructor error inside the first test that builds one.
     *
     * @return null|string[]
     */
    private static function resolveStatusCodeListParameter(
        ExtensionParameters $parameters,
        string $name,
    ): ?array {
        if (!$parameters->has($name)) {
            return null;
        }

        $patterns = $parameters->strings($name);
        if ($patterns === ['']) {
            return [];
        }

        try {
            new StatusCodePatternSet($patterns, $name);
        } catch (InvalidArgumentException $e) {
            Diagnostics::stderr('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " {$e->getMessage()}\n");

            throw new InvalidValidationPolicyConfigurationException($e->getMessage(), $e);
        }

        return $patterns;
    }

    /**
     * Issues #224 / #228: read one `strict_*` mode parameter. A missing
     * parameter resolves to `$default`; an unrecognised value (the per-call
     * enums reject `fail` — per-call is warn-only) is FATAL, because
     * silently dropping a misspelled parameter would defeat the opt-in
     * fail-loud policy this extension enforces.
     *
     * @template T of object
     *
     * @param callable(string): T $parse
     * @param T $default
     * @param string $accepted the accepted values, for the FATAL line
     * @param string $prefix the diagnostic channel, e.g. `[OpenAPI Strict Required]`
     * @param callable(?string, string, bool): void $summaryBlock
     *
     * @return T
     */
    private static function resolveMode(
        ExtensionParameters $parameters,
        string $name,
        callable $parse,
        object $default,
        string $accepted,
        string $prefix,
        callable $summaryBlock,
        ?string $githubSummaryPath,
    ): object {
        if (!$parameters->has($name)) {
            return $default;
        }

        $raw = $parameters->get($name);

        try {
            return $parse($raw);
        } catch (InvalidArgumentException $e) {
            $reason = sprintf(
                '%s=%s is not recognised. Accepted: %s.',
                $name,
                trim($raw) === '' ? '<empty>' : $raw,
                $accepted,
            );
            Diagnostics::stderr("{$prefix} FATAL: " . FailureCatalogue::tag('GSO901') . " {$reason}\n");
            $summaryBlock($githubSummaryPath, FailureCatalogue::tag('GSO901') . ' ' . $reason, true);

            throw new InvalidStrictRequiredConfigurationException($reason, $e);
        }
    }

    /**
     * Auto-discover backed enums under the configured namespace prefixes and
     * run a static drift check at bootstrap for every one bound by attribute
     * or by a `components.schemas` name in `$specs`; unbound enums are
     * skipped. A misconfiguration or strict-mode drift hard-fails the run;
     * lenient mode only emits a WARNING block.
     *
     * Runs after the spec eager-load loop so every spec is cached and
     * `OpenApiSpecLoader::getBasePath()` is configured.
     *
     * Issue #661: with `$bindingBaselineFile` set, the same scan also writes
     * the enum binding baseline (generation run) or checks the bindings
     * against it (enforcement run).
     *
     * @param list<string> $specs
     * @param null|string $generationRefusal why a generation run must not write the enum binding baseline
     */
    private static function runEnumDriftCheck(
        ExtensionParameters $parameters,
        ?string $githubSummaryPath,
        array $specs,
        ?string $bindingBaselineFile,
        BaselineStaleMode $bindingStaleMode,
        bool $generationRequested,
        ?string $generationRefusal,
    ): void {
        if (!self::resolveBooleanFlag($parameters, 'enum_drift_enabled', false)) {
            return;
        }

        // Issue #597: paratest bootstraps this extension in its master (SuiteLoader)
        // and again in every worker. The scan reads the same files in each, so a
        // worker skips it and the master — the Pest --parallel orchestrator included —
        // is the one process that evaluates and writes the step-summary block.
        $slot = getenv('TEST_TOKEN');
        if ($slot !== false && trim($slot) !== '') {
            return;
        }

        // A generation run never loads the file it is about to replace, so a
        // corrupt or missing one cannot block the run that would fix it. (The
        // coding-agent warning reads it, but tolerates either.)
        $bindingBaseline = null;
        if ($bindingBaselineFile !== null && !$generationRequested) {
            try {
                $bindingBaseline = EnumBindingBaselineFile::read($bindingBaselineFile);
            } catch (InvalidArgumentException $e) {
                Diagnostics::stderr(
                    '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO010') . " baseline.enum_bindings could not be loaded: {$e->getMessage()}\n"
                    . "  Action: generate it with `GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit`, fix the path, or remove `baseline.enum_bindings` from gesso.php.\n",
                );

                throw new InvalidBaselineConfigurationException(
                    'baseline.enum_bindings could not be loaded: ' . $e->getMessage(),
                    previous: $e,
                );
            }
        }

        $namespaces = [];
        if ($parameters->has('enum_drift_scan_namespaces')) {
            $namespaces = array_values(array_filter(
                $parameters->strings('enum_drift_scan_namespaces'),
                static fn(string $entry): bool => $entry !== '',
            ));
        }

        if ($namespaces === []) {
            $reason = 'enum_drift.enabled is true but enum_drift.scan_namespaces is empty.';
            Diagnostics::stderr(
                '[OpenAPI Enum Drift] FATAL: ' . FailureCatalogue::tag('GSO901') . " {$reason}\n"
                . '  Action: provide one or more PSR-4 namespace prefixes '
                // Doubled backslashes: the example is pasted into a single-quoted PHP string.
                . "(e.g. `'enum_drift' => ['scan_namespaces' => ['App\\\\Enums\\\\']]` in gesso.php).\n",
            );
            Diagnostics::appendGithubStepSummaryEnumDriftBlock($githubSummaryPath, FailureCatalogue::tag('GSO901') . ' ' . $reason, isFatal: true);

            throw EnumBindingException::forScan(
                EnumBindingReason::NoNamespacesConfigured,
                $reason,
            );
        }

        try {
            $fqcns = EnumScanner::scan($namespaces);
        } catch (EnumBindingException $e) {
            // A prefix Composer does not know is a wrong setting, like an empty list above.
            $code = $e->reason === EnumBindingReason::ScanNamespaceUnresolvable ? 'GSO901' : 'GSO602';
            Diagnostics::stderr('[OpenAPI Enum Drift] FATAL: ' . FailureCatalogue::tag($code) . " {$e->getMessage()}\n");
            Diagnostics::appendGithubStepSummaryEnumDriftBlock($githubSummaryPath, FailureCatalogue::tag($code) . ' ' . $e->getMessage(), isFatal: true);

            throw $e;
        }

        $failOnDrift = self::resolveBooleanFlag($parameters, 'enum_drift_fail_on_drift', true);

        try {
            $reports = EnumDriftAsserter::detectAll($fqcns, $specs, skipUnbound: true);
        } catch (EnumBindingException $e) {
            // Misconfigured bindings are setup errors, not drift signals,
            // and they fail loud regardless of $failOnDrift.
            Diagnostics::stderr('[OpenAPI Enum Drift] FATAL: ' . FailureCatalogue::tag('GSO602') . " {$e->getMessage()}\n");
            Diagnostics::appendGithubStepSummaryEnumDriftBlock($githubSummaryPath, FailureCatalogue::tag('GSO602') . ' ' . $e->getMessage(), isFatal: true);

            throw $e;
        }

        $drifting = array_values(array_filter(
            $reports,
            static fn(EnumDriftReport $r): bool => $r->hasDrift(),
        ));

        $current = [];
        foreach ($reports as $report) {
            $current[$report->enumFqcn] = $report->specPath;
        }

        // Issue #661: decided from this scan before anything is printed, so
        // a strict drift failure never leaves a freshly written baseline.
        [$gateMessage, $gateIsFatal] = match (true) {
            $bindingBaselineFile === null => ['', false],
            $generationRequested => self::writeEnumBindingBaseline(
                $bindingBaselineFile,
                $current,
                $drifting !== [] && $failOnDrift ? 'enum drift fails this run (enum_drift.fail_on_drift)' : $generationRefusal,
            ),
            default => self::evaluateEnumBindingBaseline($bindingBaseline ?? [], $current, $fqcns, $bindingStaleMode),
        };

        $bindings = '';
        if ($reports === []) {
            // Common when a codebase has not bound any enum yet (must not
            // fail) or when `enum_drift.scan_namespaces` is typo'd (the
            // user wants to see it). A NOTE surfaces the typo without
            // breaking the first case.
            Diagnostics::stderr(
                '[OpenAPI Enum Drift] NOTE: scan matched zero bound enums under '
                . 'configured prefixes (' . implode(', ', $namespaces) . '): no #[BoundToOpenApiEnum] '
                . 'and no components.schemas enum named after a class. '
                . "Check enum_drift.scan_namespaces if you expected matches.\n",
            );
        } else {
            // Issue #661: list what bound, so a renamed component that silently
            // drops a name binding shows up as a changed count.
            $bindings = self::renderEnumBindings($reports, count($fqcns));
            Diagnostics::stderr($bindings . "\n");
        }

        if ($gateMessage !== '') {
            Diagnostics::stderr($gateMessage);
        }

        $driftMessage = '';
        if ($drifting !== []) {
            $driftMessage = EnumDriftAsserter::renderMessage($drifting, $failOnDrift);
            Diagnostics::stderr($driftMessage . "\n");
        }

        // One step-summary block per run, titled by the most severe outcome.
        $body = implode("\n\n", array_filter([$bindings, rtrim($gateMessage), $driftMessage], static fn(string $part): bool => $part !== ''));
        if ($gateIsFatal) {
            Diagnostics::appendGithubStepSummaryEnumBindingBaselineBlock($githubSummaryPath, $body);

            throw new InvalidBaselineConfigurationException(rtrim($gateMessage));
        }

        if ($drifting !== []) {
            Diagnostics::appendGithubStepSummaryEnumDriftBlock($githubSummaryPath, $body, isFatal: $failOnDrift);

            if ($failOnDrift) {
                throw new EnumDriftException($drifting, $driftMessage);
            }

            return;
        }

        if ($reports !== []) {
            Diagnostics::appendGithubStepSummaryEnumBindingsBlock($githubSummaryPath, $body);
        }
    }

    /**
     * Issue #661: generation half of the enum binding baseline.
     *
     * @param array<string, string> $current enum FQCN => spec pointer, from this run's scan
     * @param null|string $refusal why this run must not write the file
     *
     * @return array{string, bool} the stderr text, and whether it is fatal
     */
    private static function writeEnumBindingBaseline(string $path, array $current, ?string $refusal): array
    {
        if ($refusal !== null) {
            return ["[Gesso] WARNING: enum binding baseline not written: {$refusal}.\n", false];
        }

        $agentWarning = BaselineGrowth::agentEnumWarning($path, $current);

        try {
            EnumBindingBaselineFile::write($path, $current);
        } catch (RuntimeException $e) {
            return ['[Gesso] FATAL: ' . FailureCatalogue::tag('GSO010') . " {$e->getMessage()}\n", true];
        }

        return [sprintf("[Gesso] Enum binding baseline written: %d binding(s) → %s\n", count($current), $path) . $agentWarning, false];
    }

    /**
     * Issue #661: enforcement half of the enum binding baseline. A listed
     * binding that no longer holds is always fatal (GSO408) — that is the
     * silent drop the baseline exists to catch; a binding missing from the
     * file follows `baseline_stale.enum_bindings` (GSO409).
     *
     * @param array<string, string> $baseline enum FQCN => spec pointer, from the committed file
     * @param array<string, string> $current enum FQCN => spec pointer, from this run's scan
     * @param list<string> $scanned every enum the scan found, bound or not
     *
     * @return array{string, bool} the stderr text, and whether it is fatal
     */
    private static function evaluateEnumBindingBaseline(array $baseline, array $current, array $scanned, BaselineStaleMode $staleMode): array
    {
        $generateHint = 'GESSO_BASELINE_GENERATE=1 vendor/bin/phpunit';
        $message = '';

        $lost = [];
        foreach ($baseline as $enum => $specPath) {
            $now = $current[$enum] ?? null;
            if ($now === $specPath) {
                continue;
            }
            $lost[] = sprintf('  - %s  ->  %s (%s)', $enum, $specPath, match (true) {
                $now !== null => "now binds to {$now}",
                in_array($enum, $scanned, true) => 'the enum is unbound now: no component of that name carries an "enum" array',
                default => 'the enum was not found under enum_drift.scan_namespaces',
            });
        }
        if ($lost !== []) {
            $message .= sprintf(
                "[Gesso] FATAL: %s %d enum binding(s) listed in the enum binding baseline no longer hold:\n%s\n"
                . "  Action: restore or rename the component, or bind the enum with #[BoundToOpenApiEnum(component: '...')]. If the change is intended, regenerate the baseline with `%s`.\n",
                FailureCatalogue::tag('GSO408'),
                count($lost),
                implode("\n", $lost),
                $generateHint,
            );
        }

        $unlisted = array_diff_key($current, $baseline);
        ksort($unlisted, SORT_STRING);
        $unlistedIsFatal = $unlisted !== [] && $staleMode === BaselineStaleMode::Fail;
        if ($unlisted !== [] && $staleMode !== BaselineStaleMode::Off) {
            $lines = [];
            foreach ($unlisted as $enum => $specPath) {
                $lines[] = sprintf('  - %s  ->  %s', $enum, $specPath);
            }
            $message .= sprintf(
                "[Gesso] %s: %s %d bound enum(s) are not listed in the enum binding baseline:\n%s\n  Action: regenerate the baseline with `%s`.\n",
                $unlistedIsFatal ? 'FATAL' : 'NOTE',
                FailureCatalogue::tag('GSO409'),
                count($unlisted),
                implode("\n", $lines),
                $generateHint,
            );
        }

        return [$message, $lost !== [] || $unlistedIsFatal];
    }

    /**
     * `N bound (X by name, Y by attribute), M unbound.` plus one
     * `Fqcn  ->  target` line per binding, in scan order.
     *
     * @param list<EnumDriftReport> $reports
     */
    private static function renderEnumBindings(array $reports, int $scanned): string
    {
        $lines = [];
        $byAttribute = 0;
        foreach ($reports as $report) {
            if ((new ReflectionEnum($report->enumFqcn))->getAttributes(BoundToOpenApiEnum::class) !== []) {
                $byAttribute++;
            }
            $lines[] = sprintf('  %s  ->  %s', $report->enumFqcn, $report->specPath);
        }

        $bound = count($reports);
        array_unshift($lines, sprintf(
            '[OpenAPI Enum Drift] %d bound (%d by name, %d by attribute), %d unbound.',
            $bound,
            $bound - $byAttribute,
            $byAttribute,
            $scanned - $bound,
        ));

        return implode("\n", $lines);
    }
}
