<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Studio\Gesso\Baseline\BaselineFileFormat;
use Studio\Gesso\Baseline\BaselineGrowth;
use Studio\Gesso\Baseline\BaselineStaleMode;
use Studio\Gesso\Baseline\CoverageBaselineEvaluator;
use Studio\Gesso\Baseline\CoverageBaselineFile;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationBaselineHitUnion;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Config\ConfigurationBridge;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\CliIo;
use Studio\Gesso\Internal\CoverageReportWriter;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\SpecDigest;
use Studio\Gesso\Internal\TerminalText;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesAsserter;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesMode;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesReport;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredAsserter;
use Studio\Gesso\Validation\Strict\StrictRequiredMode;
use Studio\Gesso\Validation\Strict\StrictRequiredReport;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function arsort;
use function count;
use function ctype_digit;
use function explode;
use function filemtime;
use function getcwd;
use function getenv;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function ord;
use function preg_replace_callback;
use function preg_split;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function substr;
use function trim;
use function unlink;

/**
 * Aggregates worker sidecars (produced by {@see CoverageReportSubscriber} in
 * paratest mode) into a single coverage report — the parallel-runner
 * counterpart to the in-process subscriber rendering.
 *
 * Designed to be invoked as a separate step after the parallel test run
 * finishes (e.g. via `gesso coverage:merge`), but the actual work
 * lives here as a class so it can be unit-tested without spawning a
 * subprocess.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 *
 * @phpstan-type MergeOptions array{
 *     sidecar_dir?: string,
 *     spec_base_path?: string,
 *     specs?: list<string>,
 *     strip_prefixes?: list<string>,
 *     output_file?: string,
 *     format?: string,
 *     junit_output?: string,
 *     json_output?: string,
 *     html_output?: string,
 *     github_step_summary?: string,
 *     console_output?: string,
 *     cleanup?: bool,
 *     min_endpoint_coverage?: float|string,
 *     min_response_coverage?: float|string,
 *     min_sdk_exercise_coverage?: float|string,
 *     min_constrained_response_coverage?: float|string,
 *     min_coverage_strict?: bool,
 *     strict_required?: string,
 *     strict_additional_properties?: string,
 *     baseline_file?: string,
 *     coverage_baseline_file?: string,
 *     coverage_baseline_stale?: string,
 *     violation_baseline_file?: string,
 *     violation_baseline_stale?: string,
 *     expect_sidecars?: int|string,
 *     config?: string,
 *     run_id?: string,
 *     help?: bool,
 *     invalid_options?: list<string>,
 *     usage_error?: string,
 * }
 *
 * @internal Not part of the package's public API. Do not use from user code.
 *           The `gesso coverage:merge` CLI surface is the documented
 *           invocation path; this class's
 *           constructor / methods may change in any release without a SemVer
 *           bump.
 */
final class CoverageMergeCommand
{
    use CliIo {
        writeStderr as private writeUnfilteredStderr;
    }

    /**
     * Issue #507: the v2 flags Gesso 3.0 removed, by option name, and the
     * spelling replacing each. Typing one is a usage error that names it.
     */
    /**
     * Flags that kept their name but whose bare `--x=<mode>` value Gesso 3.0
     * removed, and the grouped spelling replacing it.
     */
    public const REMOVED_BARE_MODES = [
        'strict_required' => '--strict-required="run=…,per_call=…"',
        'strict_additional_properties' => '--strict-additional-properties="run=…,per_call=…"',
    ];

    public const REMOVED_FLAGS = [
        'specs' => '--spec-name',
        'strip_prefixes' => '--strip-prefix',
        'json_output' => '--report=json:<path>',
        'junit_output' => '--report=junit:<path>',
        'html_output' => '--report=html:<path>',
        'console_output' => '--console-report',
        'min_endpoint_coverage' => '--min-coverage="endpoint=…"',
        'min_response_coverage' => '--min-coverage="response=…"',
        'min_sdk_exercise_coverage' => '--min-coverage="sdk_exercise=…"',
        'min_coverage_strict' => '--min-coverage="strict"',
        'baseline_file' => '--baseline="violations=…"',
        'coverage_baseline_file' => '--baseline="coverage=…"',
        'coverage_baseline_stale' => '--baseline-stale="coverage=…"',
    ];
    private const FORMATS = ['text', 'markdown', 'json', 'junit', 'html'];

    /**
     * The `gesso.php` settings, by their {@see ConfigurationBridge::phpunit()} name,
     * that default a merge option of the same name. Grouped by value type so the
     * option shape stays provable.
     */
    private const SHARED_STRINGS = [
        'sidecar_dir', 'spec_base_path', 'output_file', 'junit_output', 'json_output', 'html_output',
        'console_output', 'strict_required', 'strict_additional_properties',
        'coverage_baseline_file', 'coverage_baseline_stale',
    ];

    private const SHARED_LISTS = ['specs', 'strip_prefixes'];
    private const SHARED_PERCENTS = ['min_endpoint_coverage', 'min_response_coverage', 'min_sdk_exercise_coverage', 'min_constrained_response_coverage'];

    /** Set where a sidecar, report, or baseline file could not be read or written. */
    private bool $ioFailed = false;

    /**
     * @param null|callable(string): void $stderrWriter Optional sink for warnings; defaults to STDERR.
     */
    public function __construct(
        private mixed $stdoutWriter = null,
        private mixed $stderrWriter = null,
        private readonly string $invocation = 'gesso coverage:merge',
    ) {}

    /**
     * Parse argv into the option array consumed by {@see self::run()}. Kept
     * separate so unit tests can drive `run()` directly with a structured
     * payload while the CLI binary parses real `--flag=value` arguments.
     *
     * @param list<string> $argv excluding the script name
     *
     * @return MergeOptions
     */
    public static function parseArgv(array $argv): array
    {
        $opts = ArgvParser::parse(
            $argv,
            flags: ['cleanup', 'no_cleanup'],
            values: [
                'sidecar_dir', 'spec_base_path', 'output_file', 'format',
                'github_step_summary', 'console_report', 'strict_required', 'strict_additional_properties',
                'expect_sidecars', 'config', 'run_id',
            ],
            lists: ['spec_name' => 'specs', 'strip_prefix' => 'strip_prefixes', 'report', 'min_coverage', 'baseline', 'baseline_stale'],
            removed: self::REMOVED_FLAGS,
        );

        // Issue #507: the grouped flags fold into the internal option names
        // run() and the gesso.php defaults share. They are read off argv:
        // ArgvParser keeps only the last scalar and splits lists on every
        // comma, which would lose a path containing one.
        $typed = [];
        foreach ($argv as $arg) {
            if (str_starts_with($arg, '--')) {
                [$name, $value] = explode('=', substr($arg, 2), 2) + [1 => 'true'];
                $typed[str_replace('-', '_', $name)][] = $value;
            }
        }

        try {
            $opts = self::foldV3Spellings($opts, $typed);
        } catch (InvalidArgumentException $e) {
            $opts['usage_error'] = $e->getMessage();
        }
        unset($opts['report'], $opts['console_report'], $opts['min_coverage'], $opts['baseline'], $opts['baseline_stale']);

        if (isset($opts['no_cleanup'])) {
            $opts['cleanup'] = false;
            unset($opts['no_cleanup']);
        }
        // Cast numeric values up-front so phpstan can prove the 0..100 range
        // check in run(). Non-numeric values pass through as the raw string:
        // run()'s resolveThreshold is the single point of validation, so a
        // typo'd `--min-coverage="endpoint=eighty"` reaches the user as one
        // WARNING/FATAL instead of being dropped silently (issue #135 review C3).
        foreach (self::SHARED_PERCENTS as $threshold) {
            if (isset($opts[$threshold]) && is_numeric($opts[$threshold])) {
                $opts[$threshold] = (float) $opts[$threshold];
            }
        }
        // `ctype_digit` rather than `is_numeric`: `--expect-sidecars=3.7` is a
        // mistake, not a request for three shards.
        if (isset($opts['expect_sidecars']) && ctype_digit($opts['expect_sidecars'])) {
            $opts['expect_sidecars'] = (int) $opts['expect_sidecars'];
        }

        /** @var MergeOptions $opts */
        return $opts;
    }

    public static function usage(string $invocation = 'gesso coverage:merge'): string
    {
        return <<<USAGE
            {$invocation} — combine paratest worker sidecars into one coverage report.

            Usage:
              {$invocation} --spec-base-path=<path> [options]

            Options:
              --spec-base-path=<path>       Path to bundled spec directory (required).
              --spec-name=<name>            Spec name; repeatable or comma-separated. Defaults
                                            to spec.names, else spec.default, from
                                            gesso.php.
              --strip-prefix=<prefix>       Request-path prefix to strip; repeatable or
                                            comma-separated.
              --sidecar-dir=<path>          Worker sidecar directory. Defaults to
                                            sys_get_temp_dir()/openapi-coverage-sidecars.
              --format=<name>               text | markdown | json | junit | html. Rendering of the
                                            primary report: --output-file when given (default
                                            markdown), else stdout (default text).
              --output-file=<path>          Markdown report output path.
              --report=<format>:<path>      Also write a json | junit | html report to <path>;
                                            repeatable. JSON follows docs/coverage-json-schema.md;
                                            JUnit feeds CI test dashboards; HTML is
                                            self-contained.
              --github-step-summary=<path>  Append Markdown report to this file (also
                                            consults GITHUB_STEP_SUMMARY env var).
              --console-report=<mode>       default | all | uncovered_only | active_only | summary.
              --min-coverage="endpoint=<pct>,response=<pct>,sdk_exercise=<pct>,constrained_response=<pct>,strict=<bool>"
                                            Coverage thresholds (0-100): fully-covered
                                            endpoints, (method, path, status, content-type)
                                            responses, response schemas exercised by an SDK
                                            decoder callback, and validated responses whose
                                            schema is not unconstrained. A miss exits
                                            non-zero; strict=false only warns. Name only
                                            the members you need.
              --strict-required="run=<mode>"
                                            off | warn | fail. Aggregate worker observations
                                            and assert no schema under-description drift
                                            (Issue #224 / #226). Defaults to off. A per_call=
                                            member is accepted and left to the workers.
              --strict-additional-properties="run=<mode>"
                                            off | warn | fail. Report response properties
                                            absent from schema declarations. Defaults to off.
              --baseline="violations=<path>,coverage=<path>"
                                            violations: union the violation-baseline halves
                                            staged by a parallel `GESSO_BASELINE_GENERATE=1` run
                                            and write the merged baseline here (Issue #417).
                                            coverage: gate the merged coverage against a
                                            committed set of known-uncovered responses; with
                                            GESSO_BASELINE_GENERATE=1 set, the file is
                                            (re)written instead (Issue #481).
              --baseline-stale="coverage=<mode>"
                                            off | note | fail. How coverage-baseline entries
                                            that are covered now are reported. Defaults to note.
                                            violations=<mode>: how violation-baseline entries
                                            no worker hit are reported, against baseline.violations
                                            in gesso.php (Issue #740). Defaults to note.
              --expect-sidecars=<n>         Fail unless exactly <n> sidecars are present. Use it
                                            when the shard count is known up front (a CI matrix):
                                            a cancelled or failed job writes no sidecar at all,
                                            and the merge would otherwise under-count silently
                                            (Issue #434).
              --run-id=<id>                 Merge only the sidecars of this run (also consults
                                            GESSO_RUN_ID). Defaults to the run that wrote the
                                            newest sidecar; other runs' files are listed and left.
              --no-cleanup                  Keep sidecar files after merge (default: cleanup).
              --config=<path>               gesso.php to default the options above from
                                            (default: ./gesso.php when present). Explicit
                                            flags win; see docs/configuration.md.
              --help                        Show this message.

            Exit codes:
              0  Merge completed; warnings may have been written to stderr.
              1  A gate failed (threshold, strict, baseline, expected shard count).
              2  Command-line usage is invalid, a sidecar or baseline file cannot be
                 read, or a report or baseline file cannot be written.

            USAGE;
    }

    /**
     * @param MergeOptions $options
     *
     * @return int `EXIT_OK`; `EXIT_FAILURE` on a failed gate; `EXIT_USAGE` on misconfiguration or an I/O failure
     */
    public function run(array $options): int
    {
        $this->ioFailed = false;
        $exit = $this->merge($options);

        // Issue #507: a sidecar, report, or baseline file that cannot be read
        // or written exits 2, like every other command, even where the step
        // that failed also feeds a gate.
        return $this->ioFailed ? self::EXIT_USAGE : $exit;
    }

    /**
     * Label and renderer for the primary report: `text` is the console rendering.
     *
     * @param 'html'|'json'|'junit'|'markdown'|'text' $format
     * @param 'failed'|'off'|'passed' $gate
     *
     * @return array{string, Closure(array<string, CoverageResult>, array<string, SdkExerciseCoverageResult>, bool): string}
     */
    private static function primaryRenderer(string $format, ConsoleOutput $console, string $gate, int $baselineHits): array
    {
        return $format === 'text'
            ? ['console', static fn(array $r, array $s, bool $show): string => ConsoleCoverageRenderer::render($r, $console, $show ? $s : [], $gate, $baselineHits)]
            : CoverageReportWriter::renderer($format);
    }

    /**
     * Issue #596: split the directory into the selected run and the rest.
     * The run is `$runId` when given, else the group that wrote the newest
     * file; unscoped (pre-#596 or ext-posix-less) files form one group.
     *
     * @param list<string> $sidecars
     * @param list<string> $markers
     *
     * @return array{list<string>, list<string>, list<string>, list<string>} the run's sidecars, its markers,
     *                                                                       the ignored paths, their run ids
     *
     * @throws RuntimeException when two runs tie for newest and no run id was given
     */
    private static function scopeToRun(?string $runId, array $sidecars, array $markers): array
    {
        $groups = [];
        foreach ([...$sidecars, ...$markers] as $path) {
            $groups[CoverageSidecarReader::runIdOf($path) ?? ''][] = $path;
        }
        if ($runId === null) {
            // ponytail: newest-group selection assumes runs share a directory
            // one after another; concurrent runs in one directory must set
            // GESSO_RUN_ID. filemtime() is whole seconds, so a tie fails closed.
            $newest = array_map(
                static fn(array $paths): int => max(array_map(static fn(string $path): int => (int) @filemtime($path), $paths)),
                $groups,
            );
            arsort($newest);
            $ids = array_keys($newest);
            if (count($ids) > 1 && $newest[$ids[0]] === $newest[$ids[1]]) {
                throw new RuntimeException(sprintf(
                    'cannot tell which run is newest (run ids %s and %s wrote files in the same second); pass --run-id=<id> or set GESSO_RUN_ID',
                    $ids[0] === '' ? '(none)' : (string) $ids[0],
                    $ids[1] === '' ? '(none)' : (string) $ids[1],
                ));
            }
            $runId = (string) ($ids[0] ?? '');
        }

        $inRun = static fn(string $path): bool => (CoverageSidecarReader::runIdOf($path) ?? '') === $runId;
        $runSidecars = array_values(array_filter($sidecars, $inRun));
        // An unscoped marker (a pre-#596 worker in a mixed fleet) cannot be
        // attributed to any run, so it always counts: fail closed, as before.
        $runMarkers = array_values(array_filter(
            $markers,
            static fn(string $path): bool => $inRun($path) || CoverageSidecarReader::runIdOf($path) === null,
        ));
        $ignored = array_values(array_diff([...$sidecars, ...$markers], $runSidecars, $runMarkers));

        return [
            $runSidecars,
            $runMarkers,
            $ignored,
            array_values(array_unique(array_map(
                static fn(string $path): string => CoverageSidecarReader::runIdOf($path) ?? '(none)',
                $ignored,
            ))),
        ];
    }

    /** An option's absolutised path, or `null` when absent or empty. */
    /**
     * Fill the options the command line left unset from `gesso.php`. Paths are
     * already absolute (resolved against the file's directory). Everything the
     * bridge emits that the merge has no option for is ignored.
     *
     * @param MergeOptions $options
     * @param array<string, bool|float|int|list<string>|string> $shared
     *
     * @return MergeOptions
     */
    private static function withSharedDefaults(array $options, array $shared): array
    {
        foreach (self::SHARED_STRINGS as $key) {
            // `--format` picks the primary report and where it goes (stdout
            // without `--output-file`); the file's Markdown path must not
            // capture a primary report of another format.
            if ($key === 'output_file' && isset($options['format'])) {
                continue;
            }
            if (!isset($options[$key]) && is_string($shared[$key] ?? null)) {
                $options[$key] = $shared[$key];
            }
        }
        // ArgvParser materialises every list as `[]`, and `run()` already
        // reads an empty list as "use the default".
        foreach (self::SHARED_LISTS as $key) {
            if (($options[$key] ?? []) === [] && is_array($shared[$key] ?? null)) {
                $options[$key] = $shared[$key];
            }
        }
        foreach (self::SHARED_PERCENTS as $key) {
            $value = $shared[$key] ?? null;
            if (!isset($options[$key]) && (is_int($value) || is_float($value))) {
                $options[$key] = (float) $value;
            }
        }
        // Issue #740: `baseline.violations` is also the file the workers
        // enforced; outside generation the merge evaluates their hits on it.
        if (!isset($options['violation_baseline_file']) && is_string($shared['baseline_file'] ?? null)) {
            $options['violation_baseline_file'] = $shared['baseline_file'];
        }
        if (!isset($options['violation_baseline_stale']) && is_string($shared['baseline_stale'] ?? null)) {
            $options['violation_baseline_stale'] = $shared['baseline_stale'];
        }
        // `--baseline="violations=…"` only ever writes the merged violation baseline, so the
        // file's `baseline.violations` (an enforcement input for the workers)
        // defaults it only on a generation run.
        if (
            !isset($options['baseline_file']) &&
            is_string($shared['baseline_file'] ?? null) &&
            BaselineFileFormat::generationRequested()
        ) {
            $options['baseline_file'] = $shared['baseline_file'];
        }
        if (!isset($options['min_coverage_strict']) && is_bool($shared['min_coverage_strict'] ?? null)) {
            $options['min_coverage_strict'] = $shared['min_coverage_strict'];
        }

        return $options;
    }

    /**
     * `json_encode` already escapes C0 controls but leaves DEL and (under
     * `JSON_UNESCAPED_UNICODE`) C1 controls raw. Those bytes can only occur
     * inside string literals, so re-escaping them keeps the report
     * decode-identical while keeping them off the terminal.
     */
    private static function escapeJsonControls(string $json): string
    {
        return preg_replace_callback(
            '/\x7F|\xC2[\x80-\x9F]/',
            static fn(array $m): string => sprintf('\\u%04x', $m[0] === "\x7F" ? 0x7F : ord($m[0][1])),
            $json,
        ) ?? $json;
    }

    /**
     * Map the grouped v3 flags onto the internal option names.
     *
     * @param array<string, mixed> $opts
     * @param array<string, list<string>> $typed every value each option was given on argv
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException on a malformed value, or a bare `--strict-*=<mode>` removed in Gesso 3.0
     */
    private static function foldV3Spellings(array $opts, array $typed): array
    {
        /** @var array{console_report?: string, strict_required?: string, strict_additional_properties?: string} $opts */
        $v3 = [];
        if (isset($opts['console_report'])) {
            $v3['console_output'] = $opts['console_report'];
        }
        // Repeatable, never comma-split: the path is everything after the
        // first colon.
        foreach ($typed['report'] ?? [] as $sink) {
            [$format, $path] = explode(':', $sink, 2) + [1 => ''];
            if (!in_array($format, ['json', 'junit', 'html'], true) || trim($path) === '') {
                throw new InvalidArgumentException("--report={$sink} must be json:<path>, junit:<path> or html:<path>.");
            }
            if (isset($v3[$format . '_output'])) {
                throw new InvalidArgumentException("--report names the {$format} report twice.");
            }
            $v3[$format . '_output'] = $path;
        }
        foreach (self::members('--min-coverage', $typed['min_coverage'] ?? [], ['endpoint', 'response', 'sdk_exercise', 'constrained_response', 'strict']) as $member => $value) {
            if ($member === 'strict') {
                $v3['min_coverage_strict'] = ArgvParser::bool($value);
            } else {
                $v3["min_{$member}_coverage"] = $value;
            }
        }
        foreach (self::members('--baseline', $typed['baseline'] ?? [], ['violations', 'coverage'], paths: true) as $member => $value) {
            $v3[$member === 'violations' ? 'baseline_file' : 'coverage_baseline_file'] = $value;
        }
        // Issue #740: `violations` overrides the mode for the merged
        // violation-baseline hits; the file itself only comes from gesso.php.
        foreach (self::members('--baseline-stale', $typed['baseline_stale'] ?? [], ['coverage', 'violations']) as $member => $value) {
            $v3[$member === 'violations' ? 'violation_baseline_stale' : 'coverage_baseline_stale'] = $value;
        }

        // These two keep their name; the bare-mode value is the v2 spelling
        // Gesso 3.0 removed. Every occurrence is checked.
        foreach (array_keys(self::REMOVED_BARE_MODES) as $key) {
            $values = $typed[$key] ?? [];
            if ($values === []) {
                continue;
            }
            $flag = '--' . str_replace('_', '-', $key);
            foreach ($values as $value) {
                if (!str_contains($value, '=')) {
                    throw new InvalidArgumentException(sprintf(
                        'Unknown argument(s): %s',
                        ArgvParser::removed("{$flag}={$value}", "{$flag}=\"run={$value}\""),
                    ));
                }
            }
            // `per_call` is checked by the PHPUnit extension inside each
            // worker; it is accepted here so one string serves both.
            $members = self::members($flag, $values, ['run', 'per_call']);
            if (isset($members['per_call']) && !in_array($members['per_call'], ['off', 'warn'], true)) {
                throw new InvalidArgumentException("{$flag} per_call={$members['per_call']} is not one of off, warn.");
            }
            unset($opts[$key]);
            if (isset($members['run'])) {
                $opts[$key] = $members['run'];
            }
        }

        return [...$opts, ...$v3];
    }

    /**
     * Split each occurrence of a v3 `name=value,name=value` flag into its
     * members. In a path-valued flag a comma only separates members when a
     * member name follows it, so a path may contain one; elsewhere every comma
     * does, so a typo'd member is rejected rather than read into a value. Only `strict` may be written without a value,
     * and no value may be blank: an unset shell variable must not quietly
     * turn a gate off.
     *
     * @param list<string> $occurrences
     * @param list<string> $allowed
     *
     * @return array<string, string>
     */
    private static function members(string $flag, array $occurrences, array $allowed, bool $paths = false): array
    {
        $separator = $paths ? '/,(?=\s*(?:' . implode('|', $allowed) . ')\s*(?:=|,|$))/' : '/,/';
        $members = [];
        foreach ($occurrences as $occurrence) {
            foreach (preg_split($separator, $occurrence) ?: [] as $item) {
                if (trim($item) === '') {
                    throw new InvalidArgumentException("{$flag} has an empty member; name at least one of " . implode(', ', $allowed) . '.');
                }
                [$name, $value] = explode('=', $item, 2) + [1 => null];
                $name = trim($name);
                if (!in_array($name, $allowed, true)) {
                    throw new InvalidArgumentException(sprintf('%s does not take "%s"; expected %s.', $flag, $name, implode(', ', $allowed)));
                }
                if (isset($members[$name])) {
                    throw new InvalidArgumentException("{$flag} names {$name} twice.");
                }
                if ($value === null && $name === 'strict') {
                    $value = 'true';
                }
                if ($value === null || trim($value) === '') {
                    throw new InvalidArgumentException("{$flag} needs a value for {$name}, e.g. {$name}=….");
                }
                $members[$name] = trim($value);
            }
        }

        return $members;
    }

    /**
     * Read a generation half's `separateProcess`: why the worker's process
     * missed process-isolated tests, `null` when it ran none, or `false` when
     * the key is absent (a worker older than issue #863).
     *
     * @param array<string, mixed> $baseline
     *
     * @throws InvalidArgumentException when the value is not a string or null
     */
    private static function separateProcess(array $baseline): null|false|string
    {
        if (!array_key_exists('separateProcess', $baseline)) {
            return false;
        }

        $value = $baseline['separateProcess'];
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException('Sidecar "baseline" field "separateProcess" must be a string or null.');
        }

        return $value;
    }

    /**
     * Issue #1014: a worker's `specDigests` half, by spec name. Null when the
     * worker did not record digests.
     *
     * @param null|array<string, mixed> $half
     *
     * @return null|array<string, string>
     *
     * @throws InvalidArgumentException on an unknown version or a malformed half
     */
    private static function specDigests(?array $half): ?array
    {
        if ($half === null) {
            return null;
        }
        if (($half['version'] ?? null) !== SpecDigest::VERSION) {
            throw new InvalidArgumentException(sprintf('Unsupported "specDigests" version; this merge reads version %d.', SpecDigest::VERSION));
        }
        $digests = $half['digests'] ?? null;
        if (!is_array($digests)) {
            throw new InvalidArgumentException('Sidecar envelope "specDigests" must hold a "digests" object.');
        }

        $bySpec = [];
        foreach ($digests as $spec => $digest) {
            if (!is_string($digest)) {
                throw new InvalidArgumentException(sprintf('Sidecar envelope "specDigests" holds a non-string digest for spec "%s".', $spec));
            }
            $bySpec[(string) $spec] = $digest;
        }

        return $bySpec;
    }

    /**
     * @param MergeOptions $options
     *
     * @phpstan-impure sets `$ioFailed`, which run() reads afterwards
     */
    private function merge(array $options): int
    {
        if (($options['help'] ?? false) === true) {
            $this->writeStdout(self::usage($this->invocation));

            return self::EXIT_OK;
        }

        // Issue #507: a typo such as `--min-endpont-coverage` must not turn a
        // gate off in silence, so an unknown argument is a usage error.
        $invalid = $options['invalid_options'] ?? [];
        if ($invalid !== []) {
            return $this->usageError('Unknown argument(s): ' . implode(', ', $invalid));
        }
        if (isset($options['usage_error'])) {
            return $this->usageError($options['usage_error']);
        }

        try {
            if (($options['config'] ?? null) === '') {
                throw new InvalidGessoConfigurationException('--config must name a gesso.php file.');
            }
            $config = GessoConfig::load($options['config'] ?? null, detectSpec: !isset($options['spec_base_path']));
            YamlDocumentCache::useConfig($config);
            $shared = ConfigurationBridge::phpunit($config);
        } catch (InvalidGessoConfigurationException $e) {
            $this->writeStderr('[Gesso] FATAL: ' . FailureCatalogue::tag($e->failureCode) . " {$e->getMessage()}\n");

            return self::EXIT_USAGE;
        }
        $options = self::withSharedDefaults($options, $shared);

        $sidecarDir = $this->pathOption($options['sidecar_dir'] ?? null) ?? CoverageSidecarWriter::defaultDir();

        // Empty `--spec-name=` is treated as "use default" rather than "use no
        // specs". Otherwise a misconfigured CLI invocation would silently
        // exit with "no coverage recorded" instead of warning the user.
        $specs = $options['specs'] ?? [];

        $specBasePath = $this->pathOption($options['spec_base_path'] ?? null);
        $stripPrefixes = $options['strip_prefixes'] ?? [];
        $outputFile = $this->pathOption($options['output_file'] ?? null);
        $format = $options['format'] ?? ($outputFile === null ? 'text' : 'markdown');
        if (!in_array($format, self::FORMATS, true)) {
            return $this->usageError("Unsupported --format={$format}.");
        }
        $junitOutput = $this->pathOption($options['junit_output'] ?? null);
        $jsonOutput = $this->pathOption($options['json_output'] ?? null);
        $htmlOutput = $this->pathOption($options['html_output'] ?? null);
        $githubSummaryPath = isset($options['github_step_summary']) && $options['github_step_summary'] !== ''
            ? $options['github_step_summary']
            : (getenv('GITHUB_STEP_SUMMARY') ?: null);
        $consoleOutput = ConsoleOutput::resolve($options['console_output'] ?? null);
        $cleanup = $options['cleanup'] ?? true;
        $minStrict = $options['min_coverage_strict'] ?? true;
        $endpointResolution = $this->resolveThreshold('min_endpoint_coverage', $options['min_endpoint_coverage'] ?? null, $minStrict);
        $responseResolution = $this->resolveThreshold('min_response_coverage', $options['min_response_coverage'] ?? null, $minStrict);
        $sdkResolution = $this->resolveThreshold('min_sdk_exercise_coverage', $options['min_sdk_exercise_coverage'] ?? null, $minStrict);
        $constrainedResolution = $this->resolveThreshold('min_constrained_response_coverage', $options['min_constrained_response_coverage'] ?? null, $minStrict);
        if ($endpointResolution['fatal'] || $responseResolution['fatal'] || $sdkResolution['fatal'] || $constrainedResolution['fatal']) {
            // Strict-mode misconfiguration: a typo'd / out-of-range threshold
            // would otherwise silently disable the gate the user opted into.
            // Exit 2 mirrors the `--spec-base-path is required` config error.
            return self::EXIT_USAGE;
        }
        $minEndpointPct = $endpointResolution['value'];
        $minResponsePct = $responseResolution['value'];
        $minSdkExercisePct = $sdkResolution['value'];
        $minConstrainedResponsePct = $constrainedResolution['value'];

        try {
            $strictRequiredMode = StrictRequiredMode::fromConfigValue($options['strict_required'] ?? null);
        } catch (InvalidArgumentException $e) {
            // Same severity as a malformed threshold (exit 2). A typo here
            // silently disables the gate the user opted into via CI flag.
            $this->writeStderr(sprintf('[OpenAPI Strict Required] FATAL: ' . FailureCatalogue::tag('GSO901') . " %s\n", $e->getMessage()));

            return self::EXIT_USAGE;
        }

        try {
            $strictAdditionalPropertiesMode = StrictAdditionalPropertiesMode::fromConfigValue(
                $options['strict_additional_properties'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            $this->writeStderr(sprintf('[OpenAPI Strict Additional Properties] FATAL: ' . FailureCatalogue::tag('GSO901') . " %s\n", $e->getMessage()));

            return self::EXIT_USAGE;
        }

        $baselineFile = $this->pathOption($options['baseline_file'] ?? null);

        // Issue #481: the coverage baseline gate for parallel runs. Unlike
        // the violation baseline — whose entries are staged per worker — the
        // merged coverage state already is the whole-suite view, so this
        // command both generates and enforces from it.
        $coverageBaselineFile = $this->pathOption($options['coverage_baseline_file'] ?? null);
        $coverageBaselineGenerate = $coverageBaselineFile !== null && BaselineFileFormat::generationRequested();

        try {
            $coverageBaselineStaleMode = BaselineStaleMode::fromConfigValue($options['coverage_baseline_stale'] ?? null);
        } catch (InvalidArgumentException $e) {
            // Same severity as a malformed threshold (exit 2): a typo here
            // silently changes the gate the user opted into.
            $this->writeStderr(sprintf('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " %s\n", $e->getMessage()));

            return self::EXIT_USAGE;
        }

        if ($coverageBaselineFile === null && isset($options['coverage_baseline_stale'])) {
            $this->writeStderr(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " --baseline-stale=\"coverage=…\" is set but --baseline=\"coverage=…\" was not given; there is no baseline to evaluate staleness against.\n",
            );

            return self::EXIT_USAGE;
        }

        // Issue #740: the file the workers enforced, from gesso.php only.
        $violationBaselineFile = $this->pathOption($options['violation_baseline_file'] ?? null);

        // Mirrors the extension: a stale mode without a baseline is a
        // configuration error, whether it came from gesso.php or the flag.
        if ($violationBaselineFile === null && isset($options['violation_baseline_stale'])) {
            $this->writeStderr(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " baseline_stale.violations (or --baseline-stale=\"violations=…\") is set but no `baseline.violations` is configured. Stale evaluation needs a baseline to compare against; set `baseline.violations` or remove the stale mode.\n",
            );

            return self::EXIT_USAGE;
        }

        try {
            $violationBaselineStaleMode = BaselineStaleMode::fromConfigValue($options['violation_baseline_stale'] ?? null);
        } catch (InvalidArgumentException $e) {
            $this->writeStderr(sprintf('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " %s\n", $e->getMessage()));

            return self::EXIT_USAGE;
        }

        if ($specBasePath === null) {
            $this->writeStderr('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO901') . ' --spec-base-path is required. ' . GessoConfig::rootSpecSentence(getcwd() ?: '.') . "\n");

            return self::EXIT_USAGE;
        }

        if ($specs === []) {
            $this->writeStderr('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO901') . ' no OpenAPI spec selected: pass --spec-name, or set spec.default in gesso.php. '
                . ConfigurationBridge::specDocumentsSentence($specBasePath) . "\n");

            return self::EXIT_USAGE;
        }

        // Issue #434: the expected shard count, validated alongside the other
        // configuration errors. A typo has to exit 2 rather than quietly drop
        // the guard — the flag exists precisely to catch a shard that never
        // reported, so a silently inert one is worse than none.
        $expectSidecars = null;
        if (isset($options['expect_sidecars'])) {
            $rawExpectSidecars = $options['expect_sidecars'];
            if (!is_int($rawExpectSidecars) || $rawExpectSidecars < 1) {
                $this->writeStderr(sprintf(
                    '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO901') . " --expect-sidecars=%s is not a positive integer.\n",
                    (string) $rawExpectSidecars,
                ));

                return self::EXIT_USAGE;
            }
            $expectSidecars = $rawExpectSidecars;
        }

        // Detect worker failure markers BEFORE attempting the merge: even
        // one missing worker means the report under-counts coverage, which
        // is exactly the silent failure parallel-mode introduced. Fail
        // loudly so CI gating sees a non-zero exit.
        //
        // Issue #596: both this check and --expect-sidecars apply to one run
        // only, so leftovers from an earlier run are ignored instead of fatal.
        $runId = trim($options['run_id'] ?? '');
        if ($runId === '') {
            $runId = trim((string) getenv('GESSO_RUN_ID'));
        }

        try {
            $allSidecarPaths = CoverageSidecarReader::listPaths($sidecarDir);
            $allFailureMarkers = CoverageSidecarReader::listFailureMarkerPaths($sidecarDir);
        } catch (RuntimeException $e) {
            $this->writeStderr(sprintf('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO010') . " %s\n", $e->getMessage()));
            $this->ioFailed = true;

            return self::EXIT_FAILURE;
        }

        try {
            // Not an I/O failure: an ambiguous run selection keeps exit 1 in 3.0.
            [$sidecarPaths, $failureMarkers, $ignored, $ignoredRunIds] = self::scopeToRun(
                $runId === '' ? null : CoverageSidecarWriter::sanitise($runId),
                $allSidecarPaths,
                $allFailureMarkers,
            );
        } catch (RuntimeException $e) {
            $this->writeStderr(sprintf('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO901') . " %s\n", $e->getMessage()));

            return self::EXIT_FAILURE;
        }

        if ($ignored !== []) {
            $this->writeStderr(sprintf(
                "[Gesso] NOTE: ignoring %d sidecar/marker file(s) from other run(s) in %s (run ids: %s); they are neither merged nor deleted.\n",
                count($ignored),
                $sidecarDir,
                implode(', ', $ignoredRunIds),
            ));
        }
        if ($failureMarkers !== []) {
            $this->writeStderr(sprintf(
                '[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO405') . " %d worker(s) failed to write a sidecar; merge would under-count coverage. Markers in %s\n",
                count($failureMarkers),
                $sidecarDir,
            ));

            return self::EXIT_FAILURE;
        }
        // Every selected path shares one run id. Unscoped files would merge
        // into the next unscoped run, so only a scoped run is kept after a
        // failed gate.
        $scoped = CoverageSidecarReader::runIdOf($sidecarPaths[0] ?? '') !== null;

        // Issue #434: a shard that was cancelled, or that died before
        // ExecutionFinished, leaves neither a sidecar nor a failure marker —
        // the marker only covers "ran but could not write". Comparing against
        // a count the user knows up front is the only way that absence is
        // visible from here. Evaluated before the empty-payloads branch below
        // so "every shard died" fails for the same reason as "one shard did",
        // and before cleanup so the surviving sidecars stay for a retry.
        if ($expectSidecars !== null && count($sidecarPaths) !== $expectSidecars) {
            // An unreadable sidecar exits 2 ahead of the count (exit 1), as
            // when every sidecar was decoded up front. Only this failing path
            // pays for the extra pass.
            foreach ($sidecarPaths as $sidecarPath) {
                if ($this->readSidecar($sidecarPath) === null) {
                    return self::EXIT_FAILURE;
                }
            }
            $this->writeStderr(sprintf(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO405') . " expected %d sidecar(s) in %s but found %d; the merged report would %s. Check for a cancelled or failed shard, or correct --expect-sidecars.\n",
                $expectSidecars,
                $sidecarDir,
                count($sidecarPaths),
                count($sidecarPaths) < $expectSidecars
                    ? 'under-count coverage'
                    : 'include sidecars from another run',
            ));

            return self::EXIT_FAILURE;
        }

        if ($sidecarPaths === []) {
            // Issue #417: a generation run that produced no sidecars cannot
            // yield a baseline — but the workers already demoted every
            // failure, so returning 0 without a file would hide all of them.
            if ($baselineFile !== null) {
                $this->writeStderr(sprintf(
                    '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO416') . " --baseline=\"violations=…\" requested but no sidecars were found in %s; no baseline was written. Run the parallel suite with GESSO_BASELINE_GENERATE=1 first.\n",
                    $sidecarDir,
                ));

                return self::EXIT_FAILURE;
            }

            if ($coverageBaselineFile !== null) {
                $this->writeStderr(sprintf(
                    '[Gesso] FATAL: ' . FailureCatalogue::tag($coverageBaselineGenerate ? 'GSO416' : 'GSO406') . " --baseline=\"coverage=…\" was given but no sidecars were found in %s; the coverage baseline cannot be %s.\n",
                    $sidecarDir,
                    $coverageBaselineGenerate ? 'generated' : 'evaluated',
                ));

                return self::EXIT_FAILURE;
            }

            if ($strictAdditionalPropertiesMode === StrictAdditionalPropertiesMode::Fail) {
                $this->writeStderr(sprintf(
                    '[OpenAPI Strict Additional Properties] FATAL: ' . FailureCatalogue::tag('GSO417') . " no sidecars were found in %s; strict additional-properties evaluation cannot be completed.\n",
                    $sidecarDir,
                ));

                return self::EXIT_FAILURE;
            }

            // Strict-mode gate must fail-fast even before sidecars exist —
            // otherwise a misconfigured paratest dir or zero workers would
            // silently pass a CI gate (issue #135 review C2).
            if ($minStrict && ($minEndpointPct !== null || $minResponsePct !== null || $minSdkExercisePct !== null || $minConstrainedResponsePct !== null)) {
                $this->writeStderr(sprintf(
                    '[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO406') . " no contract test coverage was recorded; configured threshold cannot be evaluated. (no sidecars in %s)\n",
                    $sidecarDir,
                ));

                return self::EXIT_FAILURE;
            }
            $this->writeStderr(sprintf("[OpenAPI Coverage] WARNING: no sidecars found in %s\n", $sidecarDir));

            return self::EXIT_OK;
        }

        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($specBasePath, $stripPrefixes);

        // Issue #229: each merge invocation owns its trackers. Installing
        // them via setCurrent() points current() (read by the
        // StrictRequiredAsserter helpers) at these same instances, so the
        // gate evaluates against exactly the state this run aggregated.
        // resetCurrent() first drops any prior process-global state so the
        // setCurrent() overwrite-guard does not trip on a leftover instance
        // from an earlier merge invocation in the same process (the
        // PHPUnit-extension-driven test harness can call run() multiple
        // times per process).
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
        OpenApiCoverageTracker::setCurrent($coverageTracker);
        StrictRequiredTracker::setCurrent($strictRequiredTracker);
        StrictAdditionalPropertiesTracker::setCurrent($strictAdditionalPropertiesTracker);
        SdkExerciseCoverageTracker::setCurrent($sdkExerciseCoverageTracker);
        $mergedBaseline = new ViolationBaseline();
        $sidecarsWithoutBaseline = 0;
        $separateProcessReasons = [];
        $sidecarsWithoutSeparateProcess = 0;
        $sidecarsWithoutStrictRequired = 0;
        $sidecarsWithoutStrictAdditionalProperties = 0;
        $sidecarsWithoutSdkExercise = 0;
        $sidecarsWithoutDeprecations = 0;
        $sidecarsWithoutSchemaBranches = 0;
        // Issue #1014: by spec, what each worker that recorded it reported.
        $specDigests = [];
        $specDigestsMissing = [];
        $anySpecDigests = false;
        $sidecarsWithoutTestIndex = 0;
        $deprecationStates = [];
        $hitUnion = new ViolationBaselineHitUnion();
        // Each sidecar is read and folded in turn, so peak memory is the
        // merged state plus one decoded sidecar rather than every sidecar.
        $sidecarCount = count($sidecarPaths);
        foreach ($sidecarPaths as $sidecarPath) {
            $payload = $this->readSidecar($sidecarPath);
            if ($payload === null) {
                return self::EXIT_FAILURE;
            }

            try {
                $parsed = CoverageSidecarEnvelope::parse($payload);
                $coverageTracker->importStateOn($parsed['coverage']);
                if ($parsed['strictRequired'] !== null) {
                    $strictRequiredTracker->importStateOn($parsed['strictRequired']);
                } else {
                    $sidecarsWithoutStrictRequired++;
                }
                if ($parsed['strictAdditionalProperties'] !== null) {
                    $strictAdditionalPropertiesTracker->importStateOn($parsed['strictAdditionalProperties']);
                } else {
                    $sidecarsWithoutStrictAdditionalProperties++;
                }
                if ($parsed['sdkExercise'] !== null) {
                    $sdkExerciseCoverageTracker->importStateOn($parsed['sdkExercise']);
                } else {
                    $sidecarsWithoutSdkExercise++;
                }
                if ($parsed['schemaBranches'] !== null) {
                    $schemaBranchTracker->importStateOn($parsed['schemaBranches']);
                } else {
                    $sidecarsWithoutSchemaBranches++;
                }
                $workerDigests = self::specDigests($parsed['specDigests']);
                $anySpecDigests = $anySpecDigests || $workerDigests !== null;
                foreach (array_keys(is_array($parsed['coverage']['specs'] ?? null) ? $parsed['coverage']['specs'] : []) as $spec) {
                    $spec = (string) $spec;
                    if (isset($workerDigests[$spec])) {
                        $specDigests[$spec][] = $workerDigests[$spec];
                    } else {
                        $specDigestsMissing[$spec] = ($specDigestsMissing[$spec] ?? 0) + 1;
                    }
                }
                if ($parsed['testIndex'] !== null) {
                    $testIndexTracker->importStateOn($parsed['testIndex']);
                } else {
                    $sidecarsWithoutTestIndex++;
                }
                if ($parsed['deprecations'] !== null) {
                    $deprecationStates[] = $parsed['deprecations'];
                } else {
                    $sidecarsWithoutDeprecations++;
                }
                if ($parsed['baseline'] !== null) {
                    // parseDocument re-validates the embedded document
                    // (unknown baseline_version fails loudly — the
                    // mixed-fleet contract of issue #417).
                    foreach (ViolationBaselineFile::parseDocument($parsed['baseline'])->sorted() as $fingerprint) {
                        $mergedBaseline->add($fingerprint);
                    }
                    // Issue #863: an additive key, so an older worker omits it.
                    $separateProcess = self::separateProcess($parsed['baseline']);
                    if ($separateProcess === false) {
                        $sidecarsWithoutSeparateProcess++;
                    } elseif ($separateProcess !== null) {
                        $separateProcessReasons[] = $separateProcess;
                    }
                } else {
                    $sidecarsWithoutBaseline++;
                }
                if ($parsed['baselineHits'] !== null) {
                    $hitUnion->add(ViolationBaselineEnforcer::parseState($parsed['baselineHits']));
                }
            } catch (InvalidArgumentException $e) {
                $this->writeStderr(sprintf('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO010') . " invalid sidecar payload: %s\n", $e->getMessage()));

                return self::EXIT_FAILURE;
            }
        }

        // Reported before the gates below, and before any of them can return
        // non-zero: a parallel run's deprecation report is the only place the
        // residual count surfaces at all, so it must not depend on the merge
        // succeeding. Issue #499.
        $this->reportDeprecations($deprecationStates, $sidecarsWithoutDeprecations, $sidecarCount);

        // Issue #741: a pre-#741 worker wrote no skip record, which is not
        // the same as recording none.
        $statesWithoutSkips = $coverageTracker->importedStatesWithoutAttributeSkips();
        if ($statesWithoutSkips > 0) {
            $this->writeStderr(sprintf(
                "[Gesso] NOTE: %d of %d worker sidecar(s) carry no #[SkipOpenApi] record (written by an older Gesso), so the skipped-request counts are a lower bound.\n",
                $statesWithoutSkips,
                $sidecarCount,
            ));
        }

        // Issue #740: a generation run (or one with generation data) keeps
        // the #417 contract and its FATALs unchanged; only an enforcement
        // fleet's merge evaluates the hits.
        $violationStaleFailure = false;
        if ($baselineFile !== null || $sidecarsWithoutBaseline < $sidecarCount || BaselineFileFormat::generationRequested()) {
            if (!$this->handleBaseline($baselineFile, $mergedBaseline, $sidecarsWithoutBaseline, $separateProcessReasons, $sidecarsWithoutSeparateProcess, $sidecarCount)) {
                return self::EXIT_FAILURE;
            }
        } else {
            $violationStaleFailure = !$this->handleViolationBaselineStale(
                $violationBaselineFile,
                $violationBaselineStaleMode,
                $hitUnion,
                $sidecarCount,
                $expectSidecars !== null,
                $githubSummaryPath,
            );
        }

        if ($minSdkExercisePct !== null && $sidecarsWithoutSdkExercise > 0) {
            $this->writeCoverageDiagnostic(
                $minStrict ? 'FATAL' : 'WARNING',
                sprintf(
                    FailureCatalogue::tag('GSO417') . ' %d worker sidecar(s) have no SDK exercise state; '
                    . 'the merged SDK exercise gate may be incomplete. Run every worker on the same Gesso version as the merge step.',
                    $sidecarsWithoutSdkExercise,
                ),
            );
            if ($minStrict) {
                return self::EXIT_FAILURE;
            }
        }

        // CLI severity: a failed report write is FATAL and counts toward the exit code.
        $writer = new CoverageReportWriter($this->writeStderr(...), 'FATAL');
        $results = $writer->computeResults($specs, $coverageTracker);
        // Issue #741: when every HTTP call was skipped by #[SkipOpenApi], the
        // reports still list the skips. Only rendering reads these; every
        // gate below keeps reading $results.
        $reportResults = $results === [] ? $writer->computeResults($specs, $coverageTracker, forReports: true) : $results;
        $hasSdkState = $sidecarsWithoutSdkExercise < $sidecarCount;
        $sdkResults = $hasSdkState || $minSdkExercisePct !== null
            ? $writer->computeSdkResults($specs, $sdkExerciseCoverageTracker)
            : [];
        // Issue #742: any worker that recorded schema branches puts the block
        // in the report; the others are counted, not read as "saw nothing".
        if ($sidecarsWithoutSchemaBranches < $sidecarCount) {
            $reportResults = $schemaBranchTracker->attachTo($reportResults, $sidecarsWithoutSchemaBranches);
            $sdkResults = $schemaBranchTracker->attachToSdk($sdkResults, $reportResults, $sidecarsWithoutSchemaBranches);
            if ($sidecarsWithoutSchemaBranches > 0) {
                $this->writeStderr(sprintf(
                    "[Gesso] NOTE: %d worker sidecar(s) carry no schema-branch observations; the schema-branch report covers the other workers only.\n",
                    $sidecarsWithoutSchemaBranches,
                ));
            }
            // Sidecars of an older Gesso record fewer kinds (issue #867).
            $unrecorded = [];
            foreach ($schemaBranchTracker->unrecordedKinds() as $kind => $sidecars) {
                $unrecorded[$sidecars][] = $kind;
            }
            foreach ($unrecorded as $sidecars => $kinds) {
                $this->writeStderr(sprintf(
                    "[Gesso] NOTE: %d worker sidecar(s) do not record the schema-branch kind(s) %s; those locations are reported as incomplete.\n",
                    $sidecars,
                    implode(', ', $kinds),
                ));
            }
        }
        // Issue #1014: copied from the workers, never computed from the spec
        // files as they are now.
        if ($anySpecDigests) {
            foreach ($reportResults as $spec => $result) {
                $result['specDigest'] = SpecDigest::block($specDigests[(string) $spec] ?? [], $specDigestsMissing[(string) $spec] ?? 0);
                $reportResults[$spec] = $result;
            }
            // A spec with no HTTP result: no worker recorded HTTP coverage on it.
            foreach ($sdkResults as $spec => $result) {
                if (!isset($reportResults[$spec])) {
                    $result['specDigest'] = SpecDigest::block([], 0);
                    $sdkResults[$spec] = $result;
                }
            }
        }
        // Issue #1015: the same rule for the test index.
        if ($sidecarsWithoutTestIndex < $sidecarCount) {
            $reportResults = $testIndexTracker->attachTo($reportResults, $sidecarsWithoutTestIndex);
            $sdkResults = $testIndexTracker->attachToSdk($sdkResults, $reportResults, $sidecarsWithoutTestIndex);
            if ($sidecarsWithoutTestIndex > 0) {
                $this->writeStderr(sprintf(
                    "[Gesso] NOTE: %d worker sidecar(s) carry no test index; the test index covers the other workers only.\n",
                    $sidecarsWithoutTestIndex,
                ));
            }
        }
        if ($results === [] && $sdkResults === []) {
            // No report is rendered here, so skips are listed on STDERR.
            $skipRows = [];
            foreach ($specs as $spec) {
                $skipRows[$spec] = $coverageTracker->attributeSkipRowsOn($spec);
            }
            $skipNote = ConsoleCoverageRenderer::renderSkipOnlyNote($skipRows);
            if ($skipNote !== '') {
                $this->writeStderr($skipNote);
            }
            $strictGated = $minStrict && (
                $minEndpointPct !== null ||
                $minResponsePct !== null ||
                $minSdkExercisePct !== null ||
                $minConstrainedResponsePct !== null
            );
            $strictAdditionalPropertiesFailure = $this->evaluateStrictAdditionalPropertiesGate(
                $strictAdditionalPropertiesMode,
                $githubSummaryPath,
                $strictAdditionalPropertiesTracker,
                $sidecarsWithoutStrictAdditionalProperties,
                $sidecarCount,
            );
            $this->writeStderr(sprintf(
                '[OpenAPI Coverage] %s: ' . FailureCatalogue::tag('GSO406') . " no contract test coverage was recorded; %s\n",
                $strictGated ? 'FATAL' : 'WARNING',
                $strictGated
                    ? 'configured threshold cannot be evaluated. (sidecars present but recorded no observations)'
                    : 'no coverage recorded across sidecars',
            ));

            if ($coverageBaselineFile !== null) {
                // The uncovered set would be empty for lack of data, not for
                // lack of gaps — enforcing it would pass a run that validated
                // nothing, generating it would write an empty baseline.
                $this->writeStderr(
                    '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO406') . " no contract test coverage was recorded; the coverage baseline cannot be evaluated.\n",
                );
            }

            $failed = $strictGated || $strictAdditionalPropertiesFailure || $coverageBaselineFile !== null;
            // Like the coverage baseline, a violation stale failure is fixed
            // by editing the file and re-running this command, so it keeps
            // even unscoped sidecars.
            if ($cleanup && !$this->cleanupOrKeep($sidecarDir, $sidecarPaths, ($failed && $scoped) || $violationStaleFailure)) {
                return self::EXIT_FAILURE;
            }

            return $failed || $violationStaleFailure ? self::EXIT_FAILURE : self::EXIT_OK;
        }

        // Issue #783: the JSON report lists strict findings only when every
        // worker recorded them and something was observed; a partial union or
        // an empty one (the gates' "cannot be evaluated") would read as "none found".
        $strictRequiredAnalysis = $strictRequiredMode !== StrictRequiredMode::Off &&
            $sidecarsWithoutStrictRequired === 0 &&
            $strictRequiredTracker->recordedSpecsOn() !== []
            ? StrictRequiredAsserter::analyse($strictRequiredMode, $strictRequiredTracker)
            : null;
        $strictAdditionalPropertiesReports = $strictAdditionalPropertiesMode !== StrictAdditionalPropertiesMode::Off &&
            $sidecarsWithoutStrictAdditionalProperties === 0 &&
            $strictAdditionalPropertiesTracker->evaluationsOn() > 0
            ? StrictAdditionalPropertiesAsserter::detectAll($strictAdditionalPropertiesTracker)
            : null;
        [$reportResults, $sdkResults] = StrictFindings::attach(
            $reportResults,
            $sdkResults,
            $strictRequiredAnalysis['reports'] ?? null,
            $strictAdditionalPropertiesReports,
        );

        $gate = CoverageThresholdEvaluator::status($results, $sdkResults, $minEndpointPct, $minResponsePct, $minSdkExercisePct, $minConstrainedResponsePct);
        // Issue #791: a merge with --baseline="violations=…" is a generation
        // merge, so every merged entry was demoted. Enforcement hits are not
        // in the sidecars, so an enforcing parallel run reports none.
        $baselineHits = $baselineFile !== null ? $mergedBaseline->count() : 0;
        [$label, $render] = self::primaryRenderer($format, $consoleOutput, $gate, $baselineHits);
        $showSdk = CoverageReportWriter::showsSdkExercise($results, $sdkResults, $minSdkExercisePct !== null);
        $this->writeStdout($outputFile === null
            ? ($format === 'json'
                ? self::escapeJsonControls($render($reportResults, $sdkResults, $showSdk))
                : TerminalText::safe($render($reportResults, $sdkResults, $showSdk)))
            : TerminalText::safe(ConsoleCoverageRenderer::render($reportResults, $consoleOutput, $showSdk ? $sdkResults : [], $gate, $baselineHits)));

        $writeFailures = $writer->writeReports($reportResults, $sdkResults, $showSdk, $outputFile, $junitOutput, $jsonOutput, $htmlOutput, [$label, $render]);
        if ($writeFailures > 0) {
            $this->ioFailed = true;
        }
        $writer->appendGithubStepSummary($reportResults, $sdkResults, $showSdk, $githubSummaryPath);

        $httpThresholdUnavailable = $results === [] && ($minEndpointPct !== null || $minResponsePct !== null || $minConstrainedResponsePct !== null);
        if ($httpThresholdUnavailable) {
            $this->writeCoverageDiagnostic(
                $minStrict ? 'FATAL' : 'WARNING',
                FailureCatalogue::tag('GSO406') . ' no contract test coverage was recorded; configured HTTP threshold cannot be evaluated.',
            );
        }
        $thresholdFailure = ($httpThresholdUnavailable && $minStrict) || $this->evaluateThresholdGate(
            $results,
            $sdkResults,
            $httpThresholdUnavailable ? null : $minEndpointPct,
            $httpThresholdUnavailable ? null : $minResponsePct,
            $minSdkExercisePct,
            $httpThresholdUnavailable ? null : $minConstrainedResponsePct,
            $minStrict,
        );

        // Issue #226: aggregate strict_required across workers and run the
        // gate after the report is rendered so a fatal drift doesn't suppress
        // the coverage output users rely on for triage.
        $strictFailure = $this->evaluateStrictRequiredGate(
            $strictRequiredMode,
            $githubSummaryPath,
            $strictRequiredTracker,
            $sidecarsWithoutStrictRequired,
            $sidecarCount,
            $strictRequiredAnalysis,
        );
        $strictAdditionalPropertiesFailure = $this->evaluateStrictAdditionalPropertiesGate(
            $strictAdditionalPropertiesMode,
            $githubSummaryPath,
            $strictAdditionalPropertiesTracker,
            $sidecarsWithoutStrictAdditionalProperties,
            $sidecarCount,
            $strictAdditionalPropertiesReports,
        );

        $coverageBaselineFailure = $coverageBaselineFile !== null && !$this->handleCoverageBaseline(
            $coverageBaselineFile,
            $coverageBaselineGenerate,
            $coverageBaselineStaleMode,
            $results,
        );

        // Issue #481, mirroring the violation baseline's fail-before-cleanup
        // contract: keep the sidecars when the coverage baseline step failed.
        // Every recovery re-runs *this command*, not the suite — fixing a
        // typo'd path, freeing disk for the write, or accepting the reported
        // regressions with `GESSO_BASELINE_GENERATE=1`. Deleting the
        // sidecars would make each of those cost a full parallel run.
        //
        // Issue #596: any failed gate keeps a scoped run too. Deleting it would
        // leave an earlier run as the newest, and re-running this command
        // would gate that stale run instead.
        $gateFailure = $writeFailures > 0 ||
            $thresholdFailure ||
            $strictFailure ||
            $strictAdditionalPropertiesFailure;
        $cleanupFailure = $cleanup && !$this->cleanupOrKeep(
            $sidecarDir,
            $sidecarPaths,
            $coverageBaselineFailure || $violationStaleFailure || ($gateFailure && $scoped),
        );

        return $gateFailure || $coverageBaselineFailure || $violationStaleFailure || $cleanupFailure
            ? self::EXIT_FAILURE
            : self::EXIT_OK;
    }

    /**
     * One decoded sidecar, or `null` after reporting why it cannot be read
     * (an I/O failure: the merge exits 2).
     *
     * @return null|array<string, mixed>
     *
     * @phpstan-impure sets `$ioFailed`
     */
    private function readSidecar(string $path): ?array
    {
        try {
            return CoverageSidecarReader::read($path);
        } catch (RuntimeException $e) {
            $this->writeStderr(sprintf('[OpenAPI Coverage] FATAL: ' . FailureCatalogue::tag('GSO010') . " %s\n", $e->getMessage()));
            $this->ioFailed = true;

            return null;
        }
    }

    private function pathOption(?string $value): ?string
    {
        return $value !== null && $value !== '' ? $this->absolutise($value) : null;
    }

    /**
     * Issue #499: report the deprecation counts the workers staged, summed
     * across the fleet. Silence means no worker used a deprecated surface —
     * the documented "ready for the next major" signal — so a fleet that
     * cannot prove that has to say so instead of printing nothing.
     *
     * A sidecar written by a pre-#499 worker carries no deprecation half,
     * which is indistinguishable from "that worker used none". The note is
     * therefore emitted whether or not the merged count is empty: an
     * incomplete zero and an incomplete non-zero are both unsafe to read as
     * the readiness verdict.
     *
     * @param list<array<string, mixed>> $states
     */
    private function reportDeprecations(array $states, int $sidecarsWithoutDeprecations, int $sidecarCount): void
    {
        try {
            // This process's own CLI flag notices count too (#507).
            $merged = Deprecations::mergeStates([...$states, Deprecations::exportState()]);
        } catch (InvalidArgumentException $e) {
            // Never fatal: a malformed deprecation half must not fail a merge
            // whose coverage and gate data parsed cleanly. Report it instead,
            // because the alternative is silence that reads as "no
            // deprecations".
            $this->writeStderr(sprintf(
                "%s WARNING: could not read the staged deprecation state: %s The residual count is not reported for this run.\n",
                Deprecations::PREFIX,
                $e->getMessage(),
            ));

            return;
        }

        $summary = Deprecations::renderSummary($merged);
        if ($summary !== null) {
            $this->writeStderr($summary);
        }

        if ($sidecarsWithoutDeprecations === 0) {
            return;
        }

        $this->writeStderr(sprintf(
            "%s NOTE: %d of %d worker sidecar(s) carry no deprecation state (written by a Gesso version older than the deprecation channel), so %s. Upgrade every worker to the same version before reading this as a v3-readiness verdict.\n",
            Deprecations::PREFIX,
            $sidecarsWithoutDeprecations,
            $sidecarCount,
            $summary === null
                ? 'the absence of a deprecation report above does not prove the suite uses none'
                : 'the counts above are a lower bound',
        ));
    }

    /**
     * Issue #417: union the violation-baseline halves staged by
     * generation-mode workers and write the merged file. Returns `false`
     * when the merge must exit non-zero; every failure path runs before
     * sidecar cleanup so the staged data survives for a corrected retry.
     *
     * Fail-loud cases mirror the sequential generation contract:
     *  - baseline data present but no `--baseline="violations=…"`: discarding it
     *    would silently hide the violations the workers demoted.
     *  - `--baseline="violations=…"` given but some sidecar carries no baseline half
     *    (a non-generation or pre-#417 worker): the union would be a
     *    partial baseline — the exact incomplete-file hazard the
     *    sequential path refuses partial runs for.
     *  - a worker ran a process-isolated test, or does not say whether it
     *    did (issue #863): those tests record nothing in the worker's
     *    process, as in the sequential refusal of issue #858.
     *
     * @param list<string> $separateProcessReasons
     */
    private function handleBaseline(
        ?string $baselineFile,
        ViolationBaseline $merged,
        int $sidecarsWithoutBaseline,
        array $separateProcessReasons,
        int $sidecarsWithoutSeparateProcess,
        int $sidecarCount,
    ): bool {
        $sidecarsWithBaseline = $sidecarCount - $sidecarsWithoutBaseline;

        if ($baselineFile === null) {
            if ($sidecarsWithBaseline === 0) {
                return true;
            }

            $this->writeStderr(sprintf(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO416') . " %d of %d sidecar(s) carry violation-baseline data from an GESSO_BASELINE_GENERATE run, but --baseline=\"violations=…\" was not given; discarding it would silently hide the demoted violations. Re-run the merge with --baseline=\"violations=<path>\".\n",
                $sidecarsWithBaseline,
                $sidecarCount,
            ));

            return false;
        }

        if ($sidecarsWithoutBaseline > 0) {
            $this->writeStderr(sprintf(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO416') . " --baseline=\"violations=…\" requested but %d of %d sidecar(s) carry no baseline data; the union would be an incomplete baseline. Ensure every worker ran with GESSO_BASELINE_GENERATE=1 on a library version that stages baseline sidecars. No baseline was written.\n",
                $sidecarsWithoutBaseline,
                $sidecarCount,
            ));

            return false;
        }

        if ($separateProcessReasons !== []) {
            $this->writeStderr(sprintf(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO416') . " baseline generation refused because %d of %d worker sidecar(s) ran process-isolated tests (%s) — the baseline would lose the violations those tests meet. No baseline was written.\n",
                count($separateProcessReasons),
                $sidecarCount,
                implode('; ', array_unique($separateProcessReasons)),
            ));

            return false;
        }

        if ($sidecarsWithoutSeparateProcess > 0) {
            $this->writeStderr(sprintf(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO416') . " baseline generation refused because %d of %d worker sidecar(s) do not say whether process-isolated tests ran (written by an older Gesso version) — the baseline could lose the violations those tests meet. Run every worker on the same Gesso version as the merge step. No baseline was written.\n",
                $sidecarsWithoutSeparateProcess,
                $sidecarCount,
            ));

            return false;
        }

        $agentWarning = BaselineGrowth::agentWarning($baselineFile, $merged);

        try {
            ViolationBaselineFile::write($baselineFile, $merged);
        } catch (RuntimeException $e) {
            $this->writeStderr('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO010') . " {$e->getMessage()}\n");
            $this->ioFailed = true;

            return false;
        }

        $this->writeStderr(sprintf(
            "[Gesso] Baseline written: %d violation(s) → %s\n",
            $merged->count(),
            $baselineFile,
        ) . $agentWarning);

        return true;
    }

    /**
     * Issue #740: evaluate the violation baseline's stale entries on the
     * union of the hits enforcing workers staged — no single worker saw the
     * whole suite. Returns `false` when the merge must exit non-zero.
     *
     * Two findings, both gated by the stale mode (`off` silences them,
     * `fail` makes them fatal):
     *  - entries removed from the file that a worker still hit: they would
     *    no longer be suppressed, so the workers' next run fails on them;
     *  - stale entries no worker hit. Reported only when every sidecar proves
     *    its share — otherwise a NOTE says why, never "no hits": each must
     *    carry hit data, have enforced every entry the file still lists
     *    (entries removed since are fine, so kept sidecars re-merge after
     *    ratcheting down), ran its whole selection cleanly, and named shards
     *    need `--expect-sidecars` and must each arrive once.
     */
    private function handleViolationBaselineStale(
        ?string $baselineFile,
        BaselineStaleMode $staleMode,
        ViolationBaselineHitUnion $union,
        int $sidecarCount,
        bool $shardCountExpected,
        ?string $githubSummaryPath,
    ): bool {
        $withoutHits = $sidecarCount - $union->count();
        $missingHitData = sprintf(
            "[Gesso] NOTE: violation-baseline stale evaluation is skipped because %d of %d worker sidecar(s) carry no violation-baseline hit data (no baseline.violations in that worker, or a Gesso version that does not stage hits). Run every worker with the same Gesso version and configuration as the merge step.\n",
            $withoutHits,
            $sidecarCount,
        );
        if ($union->count() === 0) {
            // Decided without opening the file: a configured path that only
            // the workers can resolve must not fail a merge with nothing to
            // evaluate.
            if ($baselineFile !== null) {
                $this->writeStderr($missingHitData);
            }

            return true;
        }

        if ($baselineFile === null) {
            $this->writeStderr(sprintf(
                "[Gesso] NOTE: %d of %d worker sidecar(s) staged violation-baseline hits but the merge has no baseline to compare them with; stale evaluation is skipped. Set baseline.violations in gesso.php.\n",
                $union->count(),
                $sidecarCount,
            ));

            return true;
        }

        try {
            $baseline = ViolationBaselineFile::read($baselineFile);
        } catch (InvalidArgumentException $e) {
            $this->writeStderr('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO010') . " baseline.violations could not be loaded: {$e->getMessage()}\n");
            $this->ioFailed = true;

            return false;
        }

        $isFatal = $staleMode === BaselineStaleMode::Fail;
        $removedFailure = false;
        $stillOccurring = array_values(array_filter(
            $union->hits()->sorted(),
            static fn(ViolationFingerprint $hit): bool => !$baseline->contains($hit),
        ));
        if ($stillOccurring !== [] && $staleMode !== BaselineStaleMode::Off) {
            $this->writeStderr(sprintf(
                '[Gesso] %s: ' . FailureCatalogue::tag('GSO415') . " %d baseline %s removed from %s still occurred in this run and would no longer be suppressed:\n%s\n",
                $isFatal ? 'FATAL' : 'NOTE',
                count($stillOccurring),
                count($stillOccurring) === 1 ? 'entry' : 'entries',
                $baselineFile,
                ViolationBaselineEnforcer::renderStaleListing($stillOccurring),
            ));
            $removedFailure = $isFatal;
        }

        // The hits that were recorded are evidence even when another
        // sidecar has none; only the stale evaluation needs every worker.
        if ($withoutHits > 0) {
            $this->writeStderr($missingHitData);

            return !$removedFailure;
        }

        $enforcer = new ViolationBaselineEnforcer($baseline);
        $enforcer->markHits($union->hits());
        $unenforced = count(array_filter(
            $baseline->sorted(),
            static fn(ViolationFingerprint $entry): bool => !$union->enforcedByEveryWorker($entry),
        ));
        $duplicates = [];
        foreach ($union->duplicateShards() as $shard => $times) {
            $duplicates[] = sprintf('shard "%s" arrived %d times', $shard, $times);
        }
        $partial = $union->partialRuns();
        $named = $union->namedShardCount();

        $counts = sprintf('[Gesso] baseline: %d entries, %d hit.', $baseline->count(), $enforcer->hitCount());
        $skip = match (true) {
            $unenforced > 0 => sprintf(
                'a worker enforced a baseline that lacks %d %s of %s. Re-run the workers against the current baseline.',
                $unenforced,
                $unenforced === 1 ? 'entry' : 'entries',
                $baselineFile,
            ),
            $named > 0 && !$shardCountExpected => sprintf(
                '%d of %d worker(s) are named shards (GESSO_SIDECAR_TOKEN); stale evaluation across named shards needs --expect-sidecars=<N> so the merge can tell every shard arrived.',
                $named,
                $sidecarCount,
            ),
            $duplicates !== [] => sprintf(
                '%s (a retried job?), so --expect-sidecars cannot tell every shard arrived. Keep one sidecar per shard.',
                implode(', ', $duplicates),
            ),
            $partial !== [] => sprintf(
                '%d of %d worker(s) ran a partial selection (%s); a subset run cannot prove an entry no longer occurs. Run the full suite to evaluate removable entries.',
                count($partial),
                $sidecarCount,
                implode('; ', array_unique($partial)),
            ),
            default => null,
        };
        if ($skip !== null) {
            $this->writeStderr("{$counts} NOTE: stale evaluation is skipped because {$skip}\n");

            return !$removedFailure;
        }

        if ($staleMode === BaselineStaleMode::Off) {
            $this->writeStderr("{$counts}\n");

            return true;
        }

        // Checked after `off`, mirroring the sequential summary.
        $incomplete = $union->incomplete();
        if ($incomplete !== []) {
            $this->writeStderr(sprintf(
                "%s NOTE: stale evaluation is skipped because %d of %d worker(s) did not complete cleanly (%s). Re-run with all tests passing to evaluate removable entries.\n",
                $counts,
                count($incomplete),
                $sidecarCount,
                implode('; ', array_unique($incomplete)),
            ));

            return !$removedFailure;
        }

        $stale = $enforcer->staleEntries();
        $this->writeStderr(sprintf(
            "[Gesso] baseline: %d entries, %d hit, %d stale (removable).\n",
            $baseline->count(),
            $enforcer->hitCount(),
            count($stale),
        ));
        if ($stale === []) {
            return !$removedFailure;
        }

        $this->writeStderr(ViolationBaselineEnforcer::renderStaleMessage($stale, $isFatal));
        Diagnostics::appendGithubStepSummaryBaselineStaleBlock(
            $githubSummaryPath,
            ViolationBaselineEnforcer::renderStaleListing($stale),
            $isFatal,
            'the merge failed',
        );

        return !$removedFailure && !$isFatal;
    }

    /**
     * Issue #481: generate or enforce the coverage baseline against the
     * merged whole-suite coverage state. Returns `false` when the merge must
     * exit non-zero.
     *
     * Unlike the sequential path this has no view of whether the suite
     * passed, so a red parallel run can report responses of failed tests as
     * newly uncovered. That is the same blind spot the threshold gate has
     * here, and the merge already runs after a suite whose exit code CI
     * checks separately.
     *
     * @param array<string, CoverageResult> $results
     */
    private function handleCoverageBaseline(
        string $baselineFile,
        bool $generate,
        BaselineStaleMode $staleMode,
        array $results,
    ): bool {
        if ($results === []) {
            $this->writeStderr(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO406') . " no contract test coverage was recorded; the coverage baseline cannot be evaluated.\n",
            );

            return false;
        }

        if ($generate) {
            $collected = CoverageBaselineEvaluator::collect($results);
            $agentWarning = BaselineGrowth::agentWarning($baselineFile, $collected);

            try {
                CoverageBaselineFile::write($baselineFile, $collected);
            } catch (RuntimeException $e) {
                $this->writeStderr('[Gesso] FATAL: ' . FailureCatalogue::tag('GSO010') . " {$e->getMessage()}\n");
                $this->ioFailed = true;

                return false;
            }

            $this->writeStderr(sprintf(
                "[Gesso] Coverage baseline written: %d uncovered response(s) → %s\n",
                $collected->count(),
                $baselineFile,
            ) . $agentWarning);

            return true;
        }

        try {
            $baseline = CoverageBaselineFile::read($baselineFile);
        } catch (InvalidArgumentException $e) {
            $this->writeStderr(
                '[Gesso] FATAL: ' . FailureCatalogue::tag('GSO010') . " --baseline=\"coverage=…\" could not be loaded: {$e->getMessage()}\n",
            );
            $this->ioFailed = true;

            return false;
        }

        $verdict = CoverageBaselineEvaluator::renderVerdict(
            $baseline,
            $results,
            $staleMode,
            'GESSO_BASELINE_GENERATE=1 ' . $this->invocation,
        );
        $this->writeStderr($verdict['message']);

        return !$verdict['failed'];
    }

    /**
     * Run the threshold gate against rolled-up results. Prints the evaluator's
     * pre-formatted message to stderr when at least one threshold misses; the
     * caller decides what to do with the return value (only `strict=true`
     * misses propagate to a non-zero exit).
     *
     * @param array<string, CoverageResult> $results
     * @param array<string, SdkExerciseCoverageResult> $sdkResults
     */
    private function evaluateThresholdGate(
        array $results,
        array $sdkResults,
        ?float $minEndpointPct,
        ?float $minResponsePct,
        ?float $minSdkExercisePct,
        ?float $minConstrainedResponsePct,
        bool $strict,
    ): bool {
        if ($minEndpointPct === null && $minResponsePct === null && $minSdkExercisePct === null && $minConstrainedResponsePct === null) {
            return false;
        }

        $evaluation = CoverageThresholdEvaluator::evaluate(
            $results,
            $sdkResults,
            $minEndpointPct,
            $minResponsePct,
            $minSdkExercisePct,
            $minConstrainedResponsePct,
            $strict,
        );

        if ($evaluation['passed']) {
            return false;
        }

        $this->writeStderr($evaluation['message']);

        return $strict;
    }

    /**
     * Aggregate strict_required observations imported from worker sidecars
     * and surface any drift. Returns `true` when the run should exit
     * non-zero (Fail mode + drift, or Fail mode + zero observations);
     * Warn mode reports drift but returns `false` so the merge CLI's exit
     * stays driven by the user's intent.
     *
     * Mirrors {@see CoverageReportSubscriber::evaluateStrictRequiredGate()}
     * but translates fatality into a return value instead of `exit()`ing —
     * the CLI surface joins it with `writeFailures`/`thresholdFailure` into
     * one exit code. The subscriber's partial-run skip branch is omitted
     * here because aggregated worker output carries no per-process filter
     * context.
     *
     * Off mode short-circuits before invoking the asserter so unrelated
     * runs do not pay for spec loading and intersection diffing.
     *
     * `$analysis` is the walk the JSON report already took, if any.
     *
     * @param null|array{reports: list<StrictRequiredReport>, unresolved: list<string>, unwalkable: list<string>} $analysis
     */
    private function evaluateStrictRequiredGate(
        StrictRequiredMode $mode,
        ?string $githubSummaryPath,
        StrictRequiredTracker $strictRequiredTracker,
        int $sidecarsWithoutTracker,
        int $sidecarCount,
        ?array $analysis = null,
    ): bool {
        if ($mode === StrictRequiredMode::Off) {
            return false;
        }
        if ($this->reportNonRecordingWorkers(
            '[OpenAPI Strict Required]',
            'strict.required',
            $mode === StrictRequiredMode::Fail,
            $sidecarsWithoutTracker,
            $sidecarCount,
        )) {
            return true;
        }

        // Fail-loud guard: when the user opted into --strict-required="run=fail"
        // but no worker recorded any observation (e.g., a fleet still on the
        // pre-envelope library version, or a misconfigured paratest run),
        // the gate cannot evaluate the contract. Silent-pass here would
        // defeat the whole point of opting into fail-fast — symmetric with
        // the threshold gate's no-coverage FATAL in `run()`.
        if ($mode === StrictRequiredMode::Fail && $strictRequiredTracker->recordedSpecsOn() === []) {
            $this->writeStderr(
                '[OpenAPI Strict Required] FATAL: ' . FailureCatalogue::tag('GSO417') . ' --strict-required="run=fail" requested but '
                . 'no worker recorded any strict_required observations; the gate cannot '
                . "be evaluated. Run every worker on the same Gesso version as the merge step.\n",
            );

            return true;
        }

        ['reports' => $reports, 'unresolved' => $unresolved, 'unwalkable' => $unwalkable] = $analysis ?? StrictRequiredAsserter::analyse($mode, $strictRequiredTracker);

        foreach (StrictRequiredAsserter::renderNotes($unresolved, $unwalkable) as $note) {
            $this->writeStderr($note);
        }

        if ($reports === []) {
            return false;
        }

        $isFatal = $mode === StrictRequiredMode::Fail;
        $message = StrictRequiredAsserter::renderMessage($reports, $isFatal);
        $this->writeStderr($message . "\n");
        Diagnostics::appendGithubStepSummaryStrictRequiredBlock(
            $githubSummaryPath,
            $message,
            $isFatal,
        );

        return $isFatal;
    }

    /**
     * Issue #725: a worker records strict observations only when its own
     * `strict.*` setting is on, and leaves the half out of its sidecar
     * otherwise. Say so when a gate was asked for here, instead of evaluating
     * part of the run as if it were all of it. Returns `true` when the gate
     * must fail.
     */
    private function reportNonRecordingWorkers(
        string $prefix,
        string $configKey,
        bool $isFatal,
        int $sidecarsWithoutTracker,
        int $sidecarCount,
    ): bool {
        if ($sidecarsWithoutTracker === 0) {
            return false;
        }

        $this->writeStderr(sprintf(
            '%s %s: ' . FailureCatalogue::tag('GSO417') . ' %d of %d worker sidecar(s) carry no observations for this gate, so %s. '
            . "A worker records them only when its own `%s` setting is not `off`: set `%s['run']` in the gesso.php "
            . "the workers load, and run every worker on the same Gesso version as the merge step.\n",
            $prefix,
            $isFatal ? 'FATAL' : 'WARNING',
            $sidecarsWithoutTracker,
            $sidecarCount,
            $isFatal || $sidecarsWithoutTracker === $sidecarCount
                ? 'it cannot be evaluated'
                : 'it covers only the workers that recorded',
            $configKey,
            $configKey,
        ));

        return $isFatal;
    }

    /**
     * @param null|list<StrictAdditionalPropertiesReport> $reports the findings the JSON report already listed, if any
     */
    private function evaluateStrictAdditionalPropertiesGate(
        StrictAdditionalPropertiesMode $mode,
        ?string $githubSummaryPath,
        StrictAdditionalPropertiesTracker $tracker,
        int $sidecarsWithoutTracker,
        int $sidecarCount,
        ?array $reports = null,
    ): bool {
        if ($mode === StrictAdditionalPropertiesMode::Off) {
            return false;
        }
        if ($this->reportNonRecordingWorkers(
            '[OpenAPI Strict Additional Properties]',
            'strict.additional_properties',
            $mode === StrictAdditionalPropertiesMode::Fail,
            $sidecarsWithoutTracker,
            $sidecarCount,
        )) {
            return true;
        }
        if ($mode === StrictAdditionalPropertiesMode::Fail && $tracker->evaluationsOn() === 0) {
            $this->writeStderr(
                '[OpenAPI Strict Additional Properties] FATAL: ' . FailureCatalogue::tag('GSO417') . ' --strict-additional-properties=fail requested but '
                . "no worker exported strict additional-properties evaluations. Run every worker on the same Gesso version as the merge step.\n",
            );

            return true;
        }

        $reports ??= StrictAdditionalPropertiesAsserter::detectAll($tracker);
        if ($reports === []) {
            return false;
        }

        $isFatal = $mode === StrictAdditionalPropertiesMode::Fail;
        $message = StrictAdditionalPropertiesAsserter::renderMessage($reports, $isFatal);
        $this->writeStderr($message . "\n");
        Diagnostics::appendGithubStepSummaryStrictAdditionalPropertiesBlock(
            $githubSummaryPath,
            $message,
            $isFatal,
        );

        return $isFatal;
    }

    /**
     * Validate a percentage threshold from CLI options. Returns the parsed
     * value (or `null` when the option is absent / invalid) plus a fatal
     * flag the caller uses to short-circuit `run()` with exit 2.
     *
     * Severity follows `min_coverage_strict`:
     *  - non-strict: invalid values become a WARNING and the gate is dropped
     *    — warn-only mode tolerates misconfiguration.
     *  - strict:     invalid values become a FATAL exit-2 — a CI that opted
     *    into fail-fast must not silently lose its gate to a typo
     *    (issue #135 review C1).
     *
     * @return array{value: ?float, fatal: bool}
     */
    private function resolveThreshold(string $name, mixed $value, bool $strict): array
    {
        if ($value === null) {
            return ['value' => null, 'fatal' => false];
        }

        $parsed = CoverageThresholdEvaluator::parseThreshold($name, (string) $value);
        if (is_string($parsed)) {
            $this->writeCoverageDiagnostic($strict ? 'FATAL' : 'WARNING', FailureCatalogue::tag('GSO901') . ' ' . $parsed . '; skipping threshold gate.');

            return ['value' => null, 'fatal' => $strict];
        }

        return ['value' => $parsed, 'fatal' => false];
    }

    /**
     * Keep the merged sidecars for a retry when `$keep`, else clean them up.
     *
     * @param list<string> $merged
     */
    private function cleanupOrKeep(string $sidecarDir, array $merged, bool $keep): bool
    {
        if (!$keep) {
            return $this->cleanup($sidecarDir, $merged);
        }
        $this->writeStderr(sprintf(
            "[Gesso] Sidecars kept in %s so the merge can be retried without re-running the suite.\n",
            $sidecarDir,
        ));

        return true;
    }

    /**
     * Delete the merged sidecars and markers. Returns `false` when the
     * directory could not be inspected, so the caller exits non-zero.
     *
     * @param list<string> $merged only these are deleted; other runs' files stay (issue #596)
     */
    private function cleanup(string $sidecarDir, array $merged): bool
    {
        try {
            $paths = [
                ...CoverageSidecarReader::listPaths($sidecarDir),
                ...CoverageSidecarReader::listFailureMarkerPaths($sidecarDir),
            ];
        } catch (RuntimeException $e) {
            $this->writeCoverageDiagnostic(
                'FATAL',
                FailureCatalogue::tag('GSO010') . ' failed to inspect sidecars for cleanup: ' . $e->getMessage(),
            );
            $this->ioFailed = true;

            return false;
        }

        foreach (array_intersect($paths, $merged) as $path) {
            // Surface unlink failures: a leftover sidecar is silently merged
            // into the next run and would over-count coverage.
            if (!@unlink($path)) {
                $this->writeStderr(sprintf(
                    "[OpenAPI Coverage] WARNING: Failed to delete sidecar/marker after merge: %s\n",
                    $path,
                ));
            }
        }

        return true;
    }

    private function writeCoverageDiagnostic(string $severity, string $detail): void
    {
        $this->writeStderr(sprintf("[OpenAPI Coverage] %s: %s\n", $severity, $detail));
    }

    /**
     * Every merge diagnostic can carry sidecar-derived text (payload errors,
     * strict-gate reports, deprecation and baseline notes), so stderr gets the
     * same neutralisation as the stdout report. Overrides the {@see CliIo}
     * writer for this command only.
     */
    private function writeStderr(string $message): void
    {
        $this->writeUnfilteredStderr(TerminalText::safe($message));
    }
}
