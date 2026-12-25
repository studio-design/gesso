<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\CoverageSidecarWriter;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Internal\AgentEnvironment;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_walk_recursive;
use function chmod;
use function dirname;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function getenv;
use function glob;
use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;
use function putenv;
use function realpath;
use function rmdir;
use function str_repeat;
use function str_replace;
use function substr_count;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;
use function unlink;
use function var_export;

/**
 * Pins the merge-CLI's behavior end-to-end — sidecar dir → combined report.
 * Constructs sidecars from real exported tracker state so format drift
 * between writer/reader/merge would surface here.
 */
class CoverageMergeCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    /** A sidecar string carrying CSI, OSC 52 + BEL, 8-bit CSI, DEL, CR and BS around printable UTF-8. */
    private const HOSTILE = "red\e[31m\e]52;c;cHduZWQ=\x07\xC2\x9B2J\x7F\r\x08 é日本\tok";

    /** Every byte a terminal could act on, except the TAB and LF the reports print themselves. */
    private const TERMINAL_CONTROL = '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/';
    private string $sidecarDir = '';
    private string $outputFile = '';
    private false|string $previousRunId = false;
    private false|string $previousStepSummary = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRunId = getenv('GESSO_RUN_ID');
        putenv('GESSO_RUN_ID');
        // The merge falls back to GITHUB_STEP_SUMMARY; a CI runner's own
        // summary must not receive these tests' blocks.
        $this->previousStepSummary = getenv('GITHUB_STEP_SUMMARY');
        putenv('GITHUB_STEP_SUMMARY');
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        Deprecations::resetForTesting();

        $base = sys_get_temp_dir() . '/openapi-coverage-merge-' . uniqid('', true);
        $this->sidecarDir = $base . '/sidecars';
        $this->outputFile = $base . '/coverage-report.md';
        mkdir($this->sidecarDir, 0o755, recursive: true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->outputFile, $this->configPath(), $this->enforcedBaselinePath(), ...$this->sidecars()] as $path) {
            if (file_exists($path)) {
                @unlink($path);
            }
        }
        if (is_dir($this->sidecarDir)) {
            @rmdir($this->sidecarDir);
            @rmdir(dirname($this->sidecarDir));
        }

        // Issue #229 / S6: actively drop the process-global locator slot so
        // the orphan instance run() installed does not leak into other
        // tests that introspect ::current() between cases.
        Deprecations::resetForTesting();
        AgentEnvironment::assume(false);
        OpenApiCoverageTracker::resetCurrent();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        putenv($this->previousRunId === false ? 'GESSO_RUN_ID' : 'GESSO_RUN_ID=' . $this->previousRunId);
        putenv($this->previousStepSummary === false ? 'GITHUB_STEP_SUMMARY' : 'GITHUB_STEP_SUMMARY=' . $this->previousStepSummary);
        parent::tearDown();
    }

    /** @return iterable<string, array{array{format?: string, console_output?: string}, bool, string}> */
    public static function provideStdout_report_neutralises_terminal_controls_from_sidecar_stringsCases(): iterable
    {
        $neutralised = 'red?[31m?]52;c;cHduZWQ=??2J??? é日本';

        yield 'text' => [['console_output' => 'all'], false, $neutralised];
        yield 'markdown' => [['format' => 'markdown'], false, $neutralised];
        yield 'html' => [['format' => 'html'], false, $neutralised];
        // The XML writer already substitutes C0 controls; DEL and 8-bit CSI were left raw.
        yield 'junit' => [['format' => 'junit'], false, 'é日本'];
        yield 'console beside --output-file' => [['console_output' => 'all'], true, $neutralised];
    }

    /**
     * @return iterable<string, array{array{strict_required?: string, strict_additional_properties?: string}, int, string}>
     */
    public static function provideA_strict_gate_reports_workers_that_did_not_recordCases(): iterable
    {
        yield 'strict_required warn' => [['strict_required' => 'warn'], 0, '[OpenAPI Strict Required] WARNING: [GSO417] 1 of 2 worker sidecar(s)'];
        yield 'strict_required fail' => [['strict_required' => 'fail'], 1, '[OpenAPI Strict Required] FATAL: [GSO417] 1 of 2 worker sidecar(s)'];
        yield 'strict_additional_properties warn' => [['strict_additional_properties' => 'warn'], 0, '[OpenAPI Strict Additional Properties] WARNING: [GSO417] 1 of 2 worker sidecar(s)'];
        yield 'strict_additional_properties fail' => [['strict_additional_properties' => 'fail'], 1, '[OpenAPI Strict Additional Properties] FATAL: [GSO417] 1 of 2 worker sidecar(s)'];
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function provideA_worker_that_cannot_prove_staleness_skips_the_violation_stale_gateCases(): iterable
    {
        yield 'partial selection' => [
            ['partialRun' => '--filter'],
            '[Gesso] baseline: 3 entries, 2 hit. NOTE: stale evaluation is skipped because 1 of 2 worker(s) ran a partial selection (--filter)',
        ];
        yield 'not clean' => [
            ['incomplete' => '1 failed'],
            '[Gesso] baseline: 3 entries, 2 hit. NOTE: stale evaluation is skipped because 1 of 2 worker(s) did not complete cleanly (1 failed)',
        ];
        yield 'named shard without a shard count' => [
            ['shard' => 'b'],
            'stale evaluation across named shards needs --expect-sidecars=<N> so the merge can tell every shard arrived',
        ];
    }

    /** @return iterable<string, array{Closure(array<string, mixed>): mixed}> */
    public static function provideA_malformed_hit_half_is_an_invalid_sidecarCases(): iterable
    {
        yield 'explicit null' => [static fn(array $half): mixed => null];
        yield 'missing field' => [static function (array $half): array {
            unset($half['incomplete']);

            return $half;
        }];
        yield 'unknown version' => [static fn(array $half): array => [...$half, 'version' => 2]];
        yield 'wrong type' => [static fn(array $half): array => [...$half, 'shard' => 1]];
        yield 'bad hits document' => [static fn(array $half): array => [...$half, 'hits' => ['baseline_version' => 9, 'violations' => []]]];
    }

    /** @return iterable<string, array{string, int, null|string}> */
    public static function provideAn_entry_removed_while_it_still_occurs_is_reportedCases(): iterable
    {
        yield 'fail' => ['fail', 1, '[Gesso] FATAL: [GSO415] 1 baseline entry removed from '];
        yield 'note' => ['note', 0, '[Gesso] NOTE: [GSO415] 1 baseline entry removed from '];
        yield 'off' => ['off', 0, null];
    }

    /** @return iterable<string, array{false|string, string}> */
    public static function provideA_worker_that_missed_process_isolated_tests_refuses_the_merged_baselineCases(): iterable
    {
        yield 'isolated test' => ['1 child process(es) ran', 'refused because 1 of 2 worker sidecar(s) ran process-isolated tests (1 child process(es) ran)'];
        yield 'older worker' => [false, 'refused because 1 of 2 worker sidecar(s) do not say whether process-isolated tests ran'];
    }

    #[Test]
    public function stale_sidecars_from_an_earlier_run_are_ignored_with_a_note(): void
    {
        $this->writeTwoRuns();

        $stderr = '';
        $exit = $this->runMerge(['expect_sidecars' => 2, 'cleanup' => true], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $report = (string) file_get_contents($this->outputFile);
        $this->assertStringContainsString('`POST /v1/pets` | 1/', $report);
        $this->assertStringContainsString('`GET /v1/pets` | 0/', $report);
        $this->assertStringContainsString('[Gesso] NOTE: ignoring 2 sidecar/marker file(s)', $stderr);
        $this->assertStringContainsString('(run ids: a)', $stderr);
        $this->assertCount(2, glob($this->sidecarDir . '/*.a.json') ?: [], 'other runs are left alone');
        $this->assertSame([], glob($this->sidecarDir . '/*.b.json') ?: [], 'the merged run is cleaned up');
    }

    #[Test]
    public function run_id_option_selects_the_named_run(): void
    {
        $this->writeTwoRuns();

        $stderr = '';
        $exit = $this->runMerge(['expect_sidecars' => 2, 'run_id' => 'a'], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $report = (string) file_get_contents($this->outputFile);
        $this->assertStringContainsString('`GET /v1/pets` | 1/', $report);
        $this->assertStringContainsString('`POST /v1/pets` | 0/', $report);
        $this->assertStringContainsString('(run ids: b)', $stderr);
        $this->assertCount(2, glob($this->sidecarDir . '/*.b.json') ?: []);
    }

    #[Test]
    public function gesso_run_id_env_selects_the_run(): void
    {
        $this->writeTwoRuns();
        putenv('GESSO_RUN_ID=a');

        $stderr = '';
        $exit = $this->runMerge(['expect_sidecars' => 2], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('`GET /v1/pets` | 1/', (string) file_get_contents($this->outputFile));
        $this->assertStringContainsString('(run ids: b)', $stderr);
    }

    #[Test]
    public function a_cancelled_shard_within_the_selected_run_is_still_fatal(): void
    {
        touch($this->writeSidecar('1', 'GET', '/v1/pets', '200', 'a'), time() - 120);
        touch($this->writeSidecar('2', 'GET', '/v1/pets', '200', 'a'), time() - 120);
        $this->writeSidecar('1', 'POST', '/v1/pets', '201', 'b');

        $stderr = '';
        $exit = $this->runMerge(['expect_sidecars' => 2], $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('under-count coverage', $stderr);
    }

    #[Test]
    public function a_stale_failure_marker_from_another_run_does_not_fail_the_merge(): void
    {
        $marker = CoverageSidecarWriter::writeFailureMarker($this->sidecarDir, '9', 'simulated failure', runId: 'a');
        $this->assertNotNull($marker);
        touch($marker, time() - 120);
        $this->writeSidecar('1', 'POST', '/v1/pets', '201', 'b');

        $stderr = '';
        $exit = $this->runMerge([], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('(run ids: a)', $stderr);
    }

    #[Test]
    public function an_unscoped_failure_marker_fails_every_run(): void
    {
        // A pre-#596 worker in a mixed fleet writes no run id; its marker
        // cannot be proven stale, so it still fails the merge.
        $marker = CoverageSidecarWriter::writeFailureMarker($this->sidecarDir, '9', 'simulated failure');
        $this->assertNotNull($marker);
        touch($marker, time() - 120);
        $this->writeSidecar('1', 'POST', '/v1/pets', '201', 'b');

        $stderr = '';
        $exit = $this->runMerge(['run_id' => 'b'], $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('failed to write a sidecar', $stderr);
    }

    #[Test]
    public function runs_that_tie_for_newest_fail_closed_without_a_run_id(): void
    {
        // filemtime() is whole seconds: guessing between two runs that wrote
        // in the same second could merge stale coverage, so ask for --run-id.
        $now = time();
        touch($this->writeSidecar('1', 'GET', '/v1/pets', '200', 'a'), $now);
        touch($this->writeSidecar('1', 'POST', '/v1/pets', '201', 'b'), $now);

        $stderr = '';
        $exit = $this->runMerge([], $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('pass --run-id', $stderr);
        $this->assertCount(2, $this->sidecars(), 'nothing is deleted');
    }

    #[Test]
    public function a_failed_gate_keeps_the_run_so_a_rerun_does_not_fall_back_to_an_older_run(): void
    {
        // Run a covers 2/25 endpoints, the newer run b only 1/25.
        touch($this->writeSidecar('1', 'GET', '/v1/pets', '200', 'a'), time() - 120);
        touch($this->writeSidecar('2', 'POST', '/v1/pets', '201', 'a'), time() - 120);
        $this->writeSidecar('1', 'GET', '/v1/pets', '200', 'b');

        foreach (['first merge', 'rerun'] as $attempt) {
            $stderr = '';
            $exit = $this->runMerge(['min_endpoint_coverage' => 6.0, 'min_coverage_strict' => true, 'cleanup' => true], $stderr);

            $this->assertSame(1, $exit, $attempt);
            $this->assertStringContainsString('(run ids: a)', $stderr, $attempt);
            $this->assertStringContainsString('Sidecars kept in', $stderr, $attempt);
            $this->assertCount(1, glob($this->sidecarDir . '/*.b.json') ?: [], $attempt);
        }
    }

    #[Test]
    public function a_failed_gate_still_cleans_up_unscoped_sidecars(): void
    {
        $this->writeSidecar('1', 'GET', '/v1/pets', '200');

        $stderr = '';
        $exit = $this->runMerge(['min_endpoint_coverage' => 6.0, 'min_coverage_strict' => true, 'cleanup' => true], $stderr);

        $this->assertSame(1, $exit);
        $this->assertSame([], $this->sidecars(), 'unscoped leftovers would merge into the next run');
    }

    #[Test]
    public function parse_argv_reads_run_id(): void
    {
        $this->assertSame('ci-7', CoverageMergeCommand::parseArgv(['--run-id=ci-7'])['run_id'] ?? null);
    }

    #[Test]
    public function run_id_is_sanitised_like_the_filename(): void
    {
        $this->writeSidecar('1', 'GET', '/v1/pets', '200', 'ci/7');
        touch($this->writeSidecar('2', 'POST', '/v1/pets', '201', 'other'), time() + 120);

        $stderr = '';
        $exit = $this->runMerge(['run_id' => 'ci/7', 'expect_sidecars' => 1], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('`GET /v1/pets` | 1/', (string) file_get_contents($this->outputFile));
    }

    #[Test]
    public function merges_two_workers_into_a_combined_markdown_report(): void
    {
        // Worker 1 covers GET /v1/pets 200.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        // Worker 2 covers POST /v1/pets 201.
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'POST',
            '/v1/pets',
            '201',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '2', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertFileExists($this->outputFile);
        $contents = (string) file_get_contents($this->outputFile);
        $this->assertStringContainsString('OpenAPI Contract Test Coverage', $contents);
        $this->assertStringContainsString('GET /v1/pets', $contents);
        $this->assertStringContainsString('POST /v1/pets', $contents);

        // cleanup=true must remove all sidecars after a successful merge.
        $this->assertSame([], $this->sidecars());
    }

    #[Test]
    public function preserves_sidecars_when_cleanup_is_false(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            'cleanup' => false,
        ]);

        $this->assertSame(0, $exit);
        $this->assertCount(1, $this->sidecars());
    }

    #[Test]
    public function exits_two_when_sidecar_directory_becomes_unsafe_before_cleanup(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('POSIX permission bits are not portable to Windows');
        }

        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $sidecarDir = $this->sidecarDir;
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static function (string $msg) use ($sidecarDir): void {
                chmod($sidecarDir, 0o777);
            },
        );

        try {
            $exit = $command->run([
                'sidecar_dir' => $this->sidecarDir,
                'spec_base_path' => __DIR__ . '/../../fixtures/specs',
                'specs' => ['petstore-3.0'],
                'output_file' => $this->outputFile,
                'cleanup' => true,
            ]);
        } finally {
            chmod($this->sidecarDir, 0o755);
        }

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('FATAL: [GSO010]', $stderr);
        $this->assertStringContainsString('failed to inspect sidecars for cleanup', $stderr);
        $this->assertCount(1, $this->sidecars());
    }

    #[Test]
    public function appends_to_github_step_summary_once(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stepSummary = $this->sidecarDir . '/../step-summary.md';
        file_put_contents($stepSummary, '');

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'github_step_summary' => $stepSummary,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $contents = (string) file_get_contents($stepSummary);
        $this->assertStringContainsString('OpenAPI Contract Test Coverage', $contents);
        $this->assertSame(
            1,
            substr_count($contents, 'OpenAPI Contract Test Coverage'),
            'merge must emit a single combined report, not N partials',
        );

        @unlink($stepSummary);
    }

    #[Test]
    public function exits_two_when_sidecar_payload_is_corrupt(): void
    {
        // C1 fix: a malformed sidecar must produce exit 1 + FATAL stderr,
        // not exit 0 with a buried warning. Pre-fix, loadPayloads() caught
        // the read/decode error, wrote FATAL, and returned [] — caller
        // then took the "no sidecars" path and exited 0. CI couldn't
        // detect a corrupted worker.
        file_put_contents($this->sidecarDir . '/part-1-9999.json', '{not json');

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('FATAL: [GSO010]', $stderr);
        $this->assertStringContainsString('failed to decode', $stderr);
    }

    #[Test]
    public function exits_two_when_sidecar_directory_is_not_private(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('POSIX permission bits are not portable to Windows');
        }

        $this->assertTrue(chmod($this->sidecarDir, 0o777));
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        try {
            $exit = $command->run([
                'sidecar_dir' => $this->sidecarDir,
                'spec_base_path' => __DIR__ . '/../../fixtures/specs',
                'specs' => ['petstore-3.0'],
                'output_file' => $this->outputFile,
            ]);
        } finally {
            chmod($this->sidecarDir, 0o755);
        }

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('FATAL: [GSO010]', $stderr);
        $this->assertStringContainsString('must not be writable by group or other users', $stderr);
    }

    #[Test]
    public function exits_one_when_worker_failure_marker_present(): void
    {
        // C2 fix: a worker that crashed before writing its sidecar leaves
        // a `failed-<token>.json` marker. The merge CLI must see it and
        // exit non-zero — under-counted coverage is exactly the silent
        // failure parallel mode introduced.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));
        CoverageSidecarWriter::writeFailureMarker($this->sidecarDir, '2', 'simulated I/O failure');

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FATAL', $stderr);
        $this->assertStringContainsString('failed to write a sidecar', $stderr);
    }

    #[Test]
    public function returns_zero_with_warning_when_no_sidecars_present(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('no sidecars found', $stderr);
        $this->assertFileDoesNotExist($this->outputFile);
    }

    #[Test]
    public function expect_sidecars_fails_the_merge_when_a_shard_never_reported(): void
    {
        // Issue #434: a cancelled or crashed CI job writes neither a sidecar
        // nor a `failed-*.json` marker — the marker only covers "ran but
        // could not write" — so a count declared up front is the only
        // evidence the shard is missing. Without it the merge under-counts
        // coverage and exits 0.
        $this->writeSidecar('Unit', 'GET', '/v1/pets', '200');

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            'expect_sidecars' => 3,
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FATAL', $stderr);
        $this->assertStringContainsString('expected 3 sidecar(s)', $stderr);
        $this->assertStringContainsString('under-count coverage', $stderr);
        // The surviving sidecars stay put: the fix is to re-upload the missing
        // shard's artifact and re-run this command, not the whole suite.
        $this->assertCount(1, $this->sidecars());
    }

    #[Test]
    public function expect_sidecars_fails_the_merge_when_no_shard_reported_at_all(): void
    {
        // An empty sidecar dir is a WARNING + exit 0 by design. With a
        // declared shard count, "every shard died" has to fail for the same
        // reason "one shard died" does.
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            'expect_sidecars' => 2,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('expected 2 sidecar(s)', $stderr);
        $this->assertStringNotContainsString('no sidecars found', $stderr);
    }

    #[Test]
    public function expect_sidecars_reports_a_surplus_as_a_stale_sidecar_dir(): void
    {
        // More sidecars than shards means the dir carries leftovers from a
        // previous run, which inflates coverage just as silently as a missing
        // shard deflates it.
        $this->writeSidecar('Unit', 'GET', '/v1/pets', '200');
        $this->writeSidecar('Feature', 'POST', '/v1/pets', '201');

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            'expect_sidecars' => 1,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('include sidecars from another run', $stderr);
    }

    #[Test]
    public function expect_sidecars_merges_normally_when_the_count_matches(): void
    {
        $this->writeSidecar('Unit', 'GET', '/v1/pets', '200');
        $this->writeSidecar('Feature', 'POST', '/v1/pets', '201');

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            'expect_sidecars' => 2,
        ]);

        $this->assertSame(0, $exit);
        $report = (string) file_get_contents($this->outputFile);
        $this->assertStringContainsString('GET /v1/pets', $report);
        $this->assertStringContainsString('POST /v1/pets', $report);
    }

    #[Test]
    public function expect_sidecars_rejects_a_value_that_is_not_a_positive_integer(): void
    {
        // Exit 2 (misconfiguration), never a dropped guard: the flag exists
        // to catch a shard that never reported, so an inert one is worse than
        // no flag at all.
        $this->assertSame(3, CoverageMergeCommand::parseArgv(['--expect-sidecars=3'])['expect_sidecars']);
        $this->assertSame('3.7', CoverageMergeCommand::parseArgv(['--expect-sidecars=3.7'])['expect_sidecars']);

        foreach (['3.7', 'three', 0] as $value) {
            $stderr = '';
            $command = new CoverageMergeCommand(
                stderrWriter: static function (string $msg) use (&$stderr): void {
                    $stderr .= $msg;
                },
                stdoutWriter: static fn(string $msg): null => null,
            );

            $exit = $command->run([
                'sidecar_dir' => $this->sidecarDir,
                'spec_base_path' => __DIR__ . '/../../fixtures/specs',
                'specs' => ['petstore-3.0'],
                'expect_sidecars' => $value,
            ]);

            $this->assertSame(2, $exit, "--expect-sidecars={$value} must be a configuration error");
            $this->assertStringContainsString('is not a positive integer', $stderr);
        }
    }

    #[Test]
    public function parse_argv_decodes_long_options(): void
    {
        $opts = CoverageMergeCommand::parseArgv([
            '--spec-base-path=/tmp/spec',
            '--spec-name=front,admin',
            '--strip-prefix=/api',
            '--sidecar-dir=/tmp/sidecars',
            '--output-file=/tmp/cov.md',
            '--report=junit:/tmp/cov.junit.xml',
            '--report=json:/tmp/cov.json',
            '--report=html:/tmp/cov.html',
            '--format=json',
            '--no-cleanup',
        ]);

        $this->assertSame('json', $opts['format'] ?? null);

        $this->assertSame('/tmp/spec', $opts['spec_base_path']);
        $this->assertSame(['front', 'admin'], $opts['specs']);
        $this->assertSame(['/api'], $opts['strip_prefixes']);
        $this->assertSame('/tmp/sidecars', $opts['sidecar_dir']);
        $this->assertSame('/tmp/cov.md', $opts['output_file']);
        $this->assertSame('/tmp/cov.junit.xml', $opts['junit_output']);
        $this->assertSame('/tmp/cov.json', $opts['json_output']);
        $this->assertSame('/tmp/cov.html', $opts['html_output']);
        $this->assertFalse($opts['cleanup']);
    }

    #[Test]
    public function parse_argv_keeps_accepting_cleanup_false_as_a_spelling_of_no_cleanup(): void
    {
        // `--cleanup=false` predates `--no-cleanup` and must keep retaining
        // sidecars; dropping it from the flag list would silently fall back
        // to the cleanup default and delete them.
        $opts = CoverageMergeCommand::parseArgv(['--cleanup=false']);

        $this->assertSame([], $opts['invalid_options']);
        $this->assertFalse($opts['cleanup']);

        $this->assertTrue(CoverageMergeCommand::parseArgv(['--cleanup'])['cleanup']);
    }

    #[Test]
    public function exits_two_when_junit_output_write_fails(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        // /proc/0 is unwritable on Linux and nonexistent on macOS — file_put_contents fails closed.
        $unwritable = '/proc/0/forbidden/coverage.junit.xml';

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'junit_output' => $unwritable,
            'cleanup' => true,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('FATAL: [GSO010]', $stderr);
        $this->assertStringContainsString('JUnit XML', $stderr);
    }

    #[Test]
    public function writes_json_to_configured_path(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $jsonPath = dirname($this->sidecarDir) . '/coverage.json';

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'json_output' => $jsonPath,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertFileExists($jsonPath);

        $decoded = self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($jsonPath));
        $this->assertSame(3, $decoded['schema_version']);
        $this->assertSame('studio-design/gesso', $decoded['tool']['name']);
        $this->assertArrayHasKey('petstore-3.0', $decoded['specs']);

        @unlink($jsonPath);
    }

    #[Test]
    public function exits_two_when_json_output_write_fails(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $unwritable = '/proc/0/forbidden/coverage.json';

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'json_output' => $unwritable,
            'cleanup' => true,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('FATAL: [GSO010]', $stderr);
        $this->assertStringContainsString('JSON', $stderr);
    }

    #[Test]
    public function writes_all_four_formats_simultaneously(): void
    {
        // The "multiple format outputs are independent" contract is
        // documented in docs/coverage-json-schema.md and docs/coverage-html-output.md.
        // Pin that setting every output path writes every file — a regression
        // where one format's loop entry suppresses another would surface here.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $base = dirname($this->sidecarDir);
        $mdPath = $base . '/coverage.md';
        $junitPath = $base . '/coverage.junit.xml';
        $jsonPath = $base . '/coverage.json';
        $htmlPath = $base . '/coverage.html';

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $mdPath,
            'junit_output' => $junitPath,
            'json_output' => $jsonPath,
            'html_output' => $htmlPath,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertFileExists($mdPath);
        $this->assertFileExists($junitPath);
        $this->assertFileExists($jsonPath);
        $this->assertFileExists($htmlPath);

        @unlink($mdPath);
        @unlink($junitPath);
        @unlink($jsonPath);
        @unlink($htmlPath);
    }

    #[Test]
    public function writes_html_to_configured_path(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $htmlPath = dirname($this->sidecarDir) . '/coverage.html';

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'html_output' => $htmlPath,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertFileExists($htmlPath);

        $contents = (string) file_get_contents($htmlPath);
        $this->assertStringStartsWith('<!DOCTYPE html>', $contents);
        $this->assertStringContainsString('petstore-3.0', $contents);
        $this->assertStringContainsString('GET /v1/pets', $contents);

        @unlink($htmlPath);
    }

    #[Test]
    public function exits_two_when_html_output_write_fails(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $unwritable = '/proc/0/forbidden/coverage.html';

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'html_output' => $unwritable,
            'cleanup' => true,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('FATAL: [GSO010]', $stderr);
        $this->assertStringContainsString('HTML', $stderr);
    }

    #[Test]
    public function writes_junit_xml_to_configured_path(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $junitPath = dirname($this->sidecarDir) . '/coverage.junit.xml';

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            'junit_output' => $junitPath,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertFileExists($junitPath);
        $this->assertFileExists($this->outputFile, 'Markdown output should still be written when JUnit is enabled');

        $junitContents = (string) file_get_contents($junitPath);
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"', $junitContents);
        $this->assertStringContainsString('<testsuites', $junitContents);
        $this->assertStringContainsString('openapi.coverage.petstore-3.0', $junitContents);
        $this->assertStringContainsString('GET /v1/pets [200 application/json]', $junitContents);

        @unlink($junitPath);
    }

    #[Test]
    public function parse_argv_recognises_help_flag(): void
    {
        $this->assertTrue(CoverageMergeCommand::parseArgv(['--help'])['help'] ?? false);
        $this->assertTrue(CoverageMergeCommand::parseArgv(['-h'])['help'] ?? false);
    }

    #[Test]
    public function strip_prefixes_propagates_to_spec_loader(): void
    {
        // Behavioural pin: the merge CLI must hand `strip_prefixes` through
        // to the spec loader so downstream callers see the configured
        // prefixes. Pre-fix, the test only proved the option was accepted
        // (file written), not that it was honoured at all.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $command = new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null);
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'strip_prefixes' => ['/api', '/v2'],
            'output_file' => $this->outputFile,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame(['/api', '/v2'], OpenApiSpecLoader::getStripPrefixes());
    }

    #[Test]
    public function exit_code_constants_are_the_shared_set(): void
    {
        $this->assertSame(0, CoverageMergeCommand::EXIT_OK);
        $this->assertSame(1, CoverageMergeCommand::EXIT_FAILURE);
        $this->assertSame(2, CoverageMergeCommand::EXIT_USAGE);

        $sink = static fn(string $msg): null => null;
        $command = new CoverageMergeCommand(stdoutWriter: $sink, stderrWriter: $sink);
        $this->assertSame(
            CoverageMergeCommand::EXIT_USAGE,
            $command->run(['sidecar_dir' => $this->sidecarDir, 'specs' => ['petstore-3.0']]),
        );

        CoverageSidecarWriter::writeFailureMarker($this->sidecarDir, '1', 'simulated I/O failure');
        $this->assertSame(CoverageMergeCommand::EXIT_FAILURE, $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
        ]));
    }

    #[Test]
    public function a_stray_positional_token_is_still_ignored(): void
    {
        // Merge only warns about `invalid_options`; rejecting them is #507's v3 half.
        $options = CoverageMergeCommand::parseArgv(['coverage:merge', '--help']);

        $this->assertSame(['coverage:merge'], $options['invalid_options'] ?? null);
        $this->assertTrue($options['help'] ?? false);
    }

    #[Test]
    public function relative_sidecar_dir_is_reported_absolutised(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => 'tests/fixtures/no-such-sidecars',
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
        ]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit, $stderr);
        $this->assertStringContainsString(getcwd() . '/tests/fixtures/no-such-sidecars', $stderr);
        $this->assertStringNotContainsString('in tests/fixtures/no-such-sidecars', $stderr);
    }

    #[Test]
    public function format_json_without_output_file_writes_the_json_report_to_stdout(): void
    {
        [$exit, $stdout] = $this->mergeOneWorker(['format' => 'json']);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $report = self::assertMatchesPublishedSchema('coverage', $stdout);
        $this->assertSame(JsonCoverageRenderer::SCHEMA_VERSION, $report['schema_version']);
        $this->assertStringNotContainsString(str_repeat('=', 50), $stdout);
    }

    #[Test]
    public function direct_validation_survives_the_merge_from_whichever_worker_selected_the_row(): void
    {
        $this->assertSame(
            ['5XX' => true, 'default' => true],
            $this->mergedDirectValidation(['5XX', 'default']),
        );
        foreach ($this->sidecars() as $path) {
            @unlink($path);
        }
        $this->assertSame(
            ['5XX' => true, 'default' => false],
            $this->mergedDirectValidation(['5XX', '5XX']),
        );
    }

    #[Test]
    public function output_file_without_format_still_writes_markdown_and_keeps_the_console_on_stdout(): void
    {
        [$exit, $stdout] = $this->mergeOneWorker(['output_file' => $this->outputFile]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $this->assertStringStartsWith('## OpenAPI Contract Test Coverage', (string) file_get_contents($this->outputFile));
        $this->assertStringContainsString(str_repeat('=', 50), $stdout);
    }

    #[Test]
    public function format_json_with_output_file_writes_json_to_the_file_and_console_to_stdout(): void
    {
        [$exit, $stdout] = $this->mergeOneWorker(['format' => 'json', 'output_file' => $this->outputFile]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $report = json_decode((string) file_get_contents($this->outputFile), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertSame(JsonCoverageRenderer::SCHEMA_VERSION, $report['schema_version']);
        $this->assertStringContainsString(str_repeat('=', 50), $stdout);
    }

    #[Test]
    public function format_text_with_output_file_writes_the_console_rendering_to_the_file(): void
    {
        [$exit, $stdout] = $this->mergeOneWorker(['format' => 'text', 'output_file' => $this->outputFile]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $this->assertSame($stdout, file_get_contents($this->outputFile));
        $this->assertStringContainsString(str_repeat('=', 50), $stdout);
    }

    #[Test]
    public function console_report_active_only_collapses_specs_without_test_activity(): void
    {
        [$exit, $stdout] = $this->mergeOneWorker([
            'console_output' => CoverageMergeCommand::parseArgv(['--console-report=active_only'])['console_output'] ?? '',
            'specs' => ['petstore-3.0', 'petstore-3.1'],
        ]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $this->assertStringContainsString('[petstore-3.1] no test activity', $stdout);
        $this->assertStringContainsString('GET /v1/pets', $stdout);
    }

    #[Test]
    public function console_report_summary_prints_one_line_with_the_gate_status(): void
    {
        [$exit, $stdout] = $this->mergeOneWorker([
            'console_output' => CoverageMergeCommand::parseArgv(['--console-report=summary'])['console_output'] ?? '',
            'min_response_coverage' => '1',
        ]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $this->assertMatchesRegularExpression('/\AGesso coverage: endpoints \d+\/\d+ .*, gate passed\n\z/', $stdout);
    }

    #[Test]
    public function unsupported_format_is_a_usage_error(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'format' => 'yaml',
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
        ]);

        $this->assertSame(CoverageMergeCommand::EXIT_USAGE, $exit);
        $this->assertSame("[Gesso] Unsupported --format=yaml.\n\n" . CoverageMergeCommand::usage(), $stderr);
    }

    #[Test]
    public function format_json_prints_nothing_on_the_no_sidecars_path(): void
    {
        $stdout = '';
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'format' => 'json',
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
        ]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString('no sidecars found', $stderr);
    }

    /** @param array{format?: string, console_output?: string} $options */
    #[Test]
    #[DataProvider('provideStdout_report_neutralises_terminal_controls_from_sidecar_stringsCases')]
    public function stdout_report_neutralises_terminal_controls_from_sidecar_strings(array $options, bool $withOutputFile, string $printable): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn('petstore-3.0', 'GET', '/v1/pets', '200', 'application/json', schemaValidated: false, skipReason: self::HOSTILE);
        OpenApiCoverageTracker::current()->recordResponseOn('petstore-3.0', 'GET', '/v1/pets', '299', 'application/' . self::HOSTILE, schemaValidated: true);
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stdout = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
            stderrWriter: static fn(string $msg): null => null,
        );
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            ...$options,
            ...($withOutputFile ? ['output_file' => $this->outputFile] : []),
        ]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $this->assertDoesNotMatchRegularExpression(self::TERMINAL_CONTROL, $stdout);
        $this->assertStringContainsString($printable, $stdout);
        if ($withOutputFile) {
            // A file is not a terminal sink: the report written there keeps the sidecar bytes.
            $this->assertStringContainsString("red\e[31m", (string) file_get_contents($this->outputFile));
        }
    }

    #[Test]
    public function format_json_on_stdout_escapes_del_and_c1_controls_but_decodes_unchanged(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn('petstore-3.0', 'GET', '/v1/pets', '200', 'application/json', schemaValidated: false, skipReason: self::HOSTILE);
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stdout = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
            stderrWriter: static fn(string $msg): null => null,
        );
        $exit = $command->run([
            'format' => 'json',
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
        ]);

        $this->assertSame(CoverageMergeCommand::EXIT_OK, $exit);
        $this->assertDoesNotMatchRegularExpression(self::TERMINAL_CONTROL, $stdout);
        $strings = [];
        $report = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        array_walk_recursive($report, static function (mixed $value) use (&$strings): void {
            $strings[] = $value;
        });
        $this->assertContains(self::HOSTILE, $strings);
    }

    #[Test]
    public function stderr_neutralises_terminal_controls_from_an_invalid_sidecar_payload(): void
    {
        file_put_contents($this->sidecarDir . '/part-1-9999.json', (string) json_encode(self::coverageOnlySidecar([
            'version' => 1,
            'specs' => ['petstore-3.0' => ['GET /v1/pets' => [
                'requestReached' => false,
                'requestSkipReason' => null,
                'responses' => ['200:application/json' => ['state' => "\e]0;pwned\x07", 'hits' => 1, 'skipReason' => null]],
            ]]],
        ])));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
        ]);

        $this->assertSame(CoverageMergeCommand::EXIT_FAILURE, $exit);
        $this->assertStringContainsString('?]0;pwned?', $stderr);
        $this->assertDoesNotMatchRegularExpression(self::TERMINAL_CONTROL, $stderr);
    }

    #[Test]
    public function stderr_neutralises_lone_c1_bytes_but_keeps_well_formed_utf8(): void
    {
        // Not valid UTF-8: a Linux file name can carry the bare 8-bit CSI (0x9B)
        // and OSC (0x9D) that 8-bit terminals act on.
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );
        $command->run([
            'sidecar_dir' => $this->sidecarDir . "/a\x9B2J\x9D0;x\x07\x80 é…日本🎉",
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
        ]);

        $this->assertStringContainsString('/a?2J?0;x?? é…日本🎉', $stderr);
        $this->assertStringNotContainsString("\x9B", $stderr);
        $this->assertStringNotContainsString("\x9D", $stderr);
    }

    #[Test]
    public function usage_lists_the_exit_codes(): void
    {
        $this->assertStringContainsString('Exit codes:', CoverageMergeCommand::usage());
    }

    #[Test]
    public function exits_two_when_spec_base_path_is_missing(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'specs' => ['petstore-3.0'],
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('--spec-base-path is required', $stderr);
    }

    #[Test]
    public function empty_specs_argv_falls_back_to_default(): void
    {
        // I2 fix: `--spec-name=` parsed as empty list must not silently exit
        // with "no coverage recorded".
        $opts = CoverageMergeCommand::parseArgv([
            '--spec-base-path=' . __DIR__ . '/../../fixtures/specs',
            '--spec-name=',
        ]);
        // parseArgv strips empty entries, leaving 'specs' => []. run() must
        // not honour the empty list as "use no specs": it takes gesso.php's
        // selection, and without one reports a usage error.
        $this->assertSame([], $opts['specs']);
    }

    #[Test]
    public function exits_one_on_threshold_miss_when_strict(): void
    {
        // Issue #135: strict gate must fail-fast with exit 1 + FAIL stderr.
        // Single recorded validation against a 25-endpoint fixture is well
        // below 80%, so the gate trips reliably without per-fixture math.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 80.0,
            'min_coverage_strict' => true,
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[OpenAPI Coverage] FAIL:', $stderr);
        $this->assertStringContainsString('endpoint coverage', $stderr);
        $this->assertStringContainsString('< threshold 80%', $stderr);
    }

    #[Test]
    public function exits_one_on_threshold_miss_when_strict_is_omitted(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 80.0,
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[OpenAPI Coverage] FAIL:', $stderr);
    }

    #[Test]
    public function exits_zero_on_threshold_miss_when_not_strict(): void
    {
        // Warn-only mode: print WARN to stderr but keep the run green.
        // Lets teams adopt the gate behind a flag without breaking CI on day 1.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 80.0,
            'min_coverage_strict' => false,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[OpenAPI Coverage] WARN:', $stderr);
        $this->assertStringNotContainsString('FAIL:', $stderr);
    }

    #[Test]
    public function strict_gate_with_no_sidecars_exits_one(): void
    {
        // C2: an opt-in strict CI gate must not silently pass when paratest
        // produced zero workers / a wrong --sidecar-dir was passed. Pre-fix,
        // the empty-payload branch returned 0 with a WARNING.
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir, // empty
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 80.0,
            'min_coverage_strict' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FATAL', $stderr);
        $this->assertStringContainsString('no contract test coverage', $stderr);
    }

    #[Test]
    public function strict_gate_with_empty_recorded_coverage_exits_one(): void
    {
        // Sidecars exist but recorded no coverage (e.g. workers ran zero
        // contract assertions). Same silent-pass risk as no-sidecars.
        OpenApiCoverageTracker::current()->resetOn(); // empty state
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 80.0,
            'min_coverage_strict' => true,
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FATAL', $stderr);
        $this->assertStringContainsString('no contract test coverage', $stderr);
    }

    #[Test]
    public function warn_only_gate_with_no_sidecars_keeps_existing_warning_path(): void
    {
        // Backwards compat: warn-only mode (or threshold absent) keeps the
        // pre-#135 "no sidecars found" warning + exit 0.
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 80.0,
            'min_coverage_strict' => false,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('no sidecars found', $stderr);
    }

    #[Test]
    public function exits_one_on_response_only_threshold_miss_when_strict(): void
    {
        // Pin the response-only configuration end-to-end through the CLI;
        // merge gate must distinguish endpoint vs response misses.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_response_coverage' => 80.0,
            'min_coverage_strict' => true,
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAIL', $stderr);
        $this->assertStringContainsString('response coverage', $stderr);
        $this->assertStringNotContainsString('endpoint coverage', $stderr);
    }

    #[Test]
    public function exits_zero_when_threshold_met(): void
    {
        // No threshold-related stderr noise on the happy path.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 0.0, // any non-negative coverage clears 0%
            'min_coverage_strict' => true,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('FAIL:', $stderr);
        $this->assertStringNotContainsString('WARN:', $stderr);
    }

    #[Test]
    public function parse_argv_decodes_threshold_flags(): void
    {
        $opts = CoverageMergeCommand::parseArgv([
            '--spec-base-path=/tmp/spec',
            '--min-coverage=endpoint=80,response=70.5,sdk_exercise=100,strict',
        ]);

        $this->assertSame(80.0, $opts['min_endpoint_coverage']);
        $this->assertSame(70.5, $opts['min_response_coverage']);
        $this->assertSame(100.0, $opts['min_sdk_exercise_coverage']);
        $this->assertTrue($opts['min_coverage_strict']);
    }

    #[Test]
    public function usage_documents_sdk_exercise_threshold(): void
    {
        $this->assertStringContainsString('sdk_exercise=<pct>', CoverageMergeCommand::usage());
    }

    #[Test]
    public function parse_argv_preserves_non_numeric_sdk_threshold_for_validation(): void
    {
        $opts = CoverageMergeCommand::parseArgv(['--min-coverage=sdk_exercise=all']);

        $this->assertSame('all', $opts['min_sdk_exercise_coverage']);
    }

    #[Test]
    public function invalid_sdk_threshold_exits_two_in_strict_mode(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'min_sdk_exercise_coverage' => 'all',
            'min_coverage_strict' => true,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('min_sdk_exercise_coverage', $stderr);
    }

    #[Test]
    public function invalid_sdk_threshold_warns_in_non_strict_mode(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_sdk_exercise_coverage' => 101.0,
            'min_coverage_strict' => false,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('WARNING', $stderr);
        $this->assertStringContainsString('min_sdk_exercise_coverage', $stderr);
    }

    #[Test]
    public function merge_hides_sdk_exercise_from_stdout_when_no_worker_used_the_harness(): void
    {
        $coverage = new OpenApiCoverageTracker();
        $coverage->recordResponseOn('sdk-exercise-coverage', 'GET', '/pets', '200', 'application/json', schemaValidated: true);
        CoverageSidecarWriter::write($this->sidecarDir, '1', CoverageSidecarEnvelope::build(
            coverageState: $coverage->exportStateOn(),
            strictRequiredState: (new StrictRequiredTracker())->exportStateOn(),
            strictAdditionalPropertiesState: (new StrictAdditionalPropertiesTracker())->exportStateOn(),
            sdkExerciseState: (new SdkExerciseCoverageTracker())->exportStateOn(),
        ));
        $jsonPath = dirname($this->sidecarDir) . '/sdk-unused.json';
        $stdout = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $message) use (&$stdout): void {
                $stdout .= $message;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['sdk-exercise-coverage'],
            'json_output' => $jsonPath,
            'cleanup' => true,
        ]);

        /** @var array<string, mixed> $payload */
        $payload = self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($jsonPath));
        @unlink($jsonPath);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[sdk-exercise-coverage] endpoints:', $stdout);
        $this->assertStringNotContainsString('SDK', $stdout);
        $this->assertSame(5, $payload['aggregate']['sdk_exercise']['response_total']);
    }

    #[Test]
    public function merges_sdk_exercise_observations_into_json_v3_output(): void
    {
        $this->writeSdkSidecar('1', [
            ['GET', '/pets', '200', 'application/json'],
        ]);
        $this->writeSdkSidecar('2', [
            ['GET', '/pets', '2xx', 'application/json'],
        ]);
        $jsonPath = dirname($this->sidecarDir) . '/sdk-coverage.json';
        $stdout = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $message) use (&$stdout): void {
                $stdout .= $message;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['sdk-exercise-coverage'],
            'json_output' => $jsonPath,
            'cleanup' => true,
        ]);

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) file_get_contents($jsonPath), true);
        $this->assertSame(0, $exit);
        $this->assertSame(3, $payload['schema_version']);
        $this->assertSame(5, $payload['aggregate']['sdk_exercise']['response_total']);
        $this->assertSame(2, $payload['aggregate']['sdk_exercise']['response_exercised']);
        $this->assertStringContainsString('SDK responses: 2/5 exercised (40%)', $stdout);
        @unlink($jsonPath);
    }

    #[Test]
    public function strict_sdk_gate_rejects_a_mixed_fleet_and_preserves_sidecars(): void
    {
        $this->writeSdkSidecar('1', [
            ['GET', '/pets', '200', 'application/json'],
        ]);
        CoverageSidecarWriter::write(
            $this->sidecarDir,
            '2',
            self::coverageOnlySidecar((new OpenApiCoverageTracker())->exportStateOn()),
        );
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
            stdoutWriter: static fn(string $message): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['sdk-exercise-coverage'],
            'min_sdk_exercise_coverage' => 0.0,
            'min_coverage_strict' => true,
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('1 worker sidecar(s) have no SDK exercise state', $stderr);
        $this->assertCount(2, $this->sidecars());
    }

    #[Test]
    public function warn_only_sdk_gate_reports_mixed_fleet_and_evaluates_available_state(): void
    {
        $this->writeSdkSidecar('1', [
            ['GET', '/pets', '200', 'application/json'],
        ]);
        CoverageSidecarWriter::write(
            $this->sidecarDir,
            '2',
            self::coverageOnlySidecar((new OpenApiCoverageTracker())->exportStateOn()),
        );
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
            stdoutWriter: static fn(string $message): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['sdk-exercise-coverage'],
            'min_sdk_exercise_coverage' => 100.0,
            'min_coverage_strict' => false,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('WARNING: [GSO417] 1 worker sidecar(s) have no SDK exercise state', $stderr);
        $this->assertStringContainsString('SDK exercise coverage 20% < threshold 100%', $stderr);
        $this->assertSame([], $this->sidecars());
    }

    #[Test]
    public function strict_sdk_gate_fails_when_no_sidecars_exist(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['sdk-exercise-coverage'],
            'min_sdk_exercise_coverage' => 0.0,
            'min_coverage_strict' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('configured threshold cannot be evaluated', $stderr);
    }

    #[Test]
    public function strict_sdk_threshold_passes_and_fails_against_merged_totals(): void
    {
        $this->writeSdkSidecar('1', [
            ['GET', '/pets', '200', 'application/json'],
        ]);
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
            stdoutWriter: static fn(string $message): null => null,
        );
        $options = [
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['sdk-exercise-coverage'],
            'min_coverage_strict' => true,
            'cleanup' => false,
        ];

        $this->assertSame(0, $command->run([
            ...$options,
            'min_sdk_exercise_coverage' => 20.0,
        ]));
        $this->assertSame(1, $command->run([
            ...$options,
            'min_sdk_exercise_coverage' => 100.0,
        ]));
        $this->assertStringContainsString('SDK exercise coverage 20% < threshold 100%', $stderr);
    }

    #[Test]
    public function strict_sdk_threshold_rejects_an_empty_eligible_denominator(): void
    {
        $this->writeSdkSidecar('1', []);
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
            stdoutWriter: static fn(string $message): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['non-json-content-schema'],
            'min_sdk_exercise_coverage' => 0.0,
            'min_coverage_strict' => true,
            'cleanup' => false,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no eligible response schemas', $stderr);
    }

    #[Test]
    public function sdk_sidecar_with_a_baseline_half_merges_with_the_baseline(): void
    {
        $envelope = $this->sdkEnvelope([
            ['GET', '/pets', '200', 'application/json'],
        ]);
        $envelope['baseline'] = [...ViolationBaselineFile::toDocument(new ViolationBaseline()), 'separateProcess' => null];
        CoverageSidecarWriter::write($this->sidecarDir, '1', $envelope);
        $baselinePath = dirname($this->sidecarDir) . '/baseline.json';
        $command = new CoverageMergeCommand(
            stderrWriter: static fn(string $message): null => null,
            stdoutWriter: static fn(string $message): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['sdk-exercise-coverage'],
            'baseline_file' => $baselinePath,
            'min_sdk_exercise_coverage' => 20.0,
            'min_coverage_strict' => true,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertFileExists($baselinePath);
        @unlink($baselinePath);
    }

    #[Test]
    public function unknown_sdk_tracker_version_is_fatal_and_preserves_sidecar(): void
    {
        $envelope = $this->sdkEnvelope([
            ['GET', '/pets', '200', 'application/json'],
        ]);
        $envelope['sdkExercise']['version'] = 99;
        CoverageSidecarWriter::write($this->sidecarDir, '1', $envelope);
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['sdk-exercise-coverage'],
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Unsupported SDK exercise coverage state version', $stderr);
        $this->assertCount(1, $this->sidecars());
    }

    #[Test]
    public function parse_argv_treats_strict_false_value_as_false(): void
    {
        // Symmetry with the existing `cleanup` flag: `--min-coverage-strict=false`
        // must turn the gate into warn-only, not silently flip it on.
        $opts = CoverageMergeCommand::parseArgv([
            '--spec-base-path=/tmp/spec',
            '--min-coverage=strict=false',
        ]);

        $this->assertFalse($opts['min_coverage_strict']);
    }

    #[Test]
    public function out_of_range_threshold_warns_when_not_strict(): void
    {
        // Warn-only path: a typo'd threshold must surface as a WARNING but
        // not break a CI that opted out of fail-fast gating.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 150.0, // out of 0..100 range
            'min_coverage_strict' => false,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('WARNING', $stderr);
        $this->assertStringContainsString('min_endpoint_coverage', $stderr);
    }

    #[Test]
    public function out_of_range_threshold_exits_two_when_strict(): void
    {
        // C1: silent-failure-hunter & code-reviewer flagged that strict mode
        // must treat a typo'd threshold as a config error, not silently
        // disable the gate. Mirrors how `--spec-base-path` missing exits 2.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 150.0,
            'min_coverage_strict' => true,
            'cleanup' => true,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('FATAL: [GSO901]', $stderr);
        $this->assertStringContainsString('min_endpoint_coverage', $stderr);
    }

    #[Test]
    public function non_numeric_threshold_warns_when_not_strict(): void
    {
        // C3: parseArgv used to silently drop non-numeric values, so run()
        // never saw them. After C3 the raw string flows through and run()
        // is the single place that warns / fails.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 'eighty',
            'min_coverage_strict' => false,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('WARNING', $stderr);
        $this->assertStringContainsString("min_endpoint_coverage='eighty'", $stderr);
    }

    #[Test]
    public function non_numeric_threshold_exits_two_when_strict(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'min_endpoint_coverage' => 'eighty',
            'min_coverage_strict' => true,
            'cleanup' => true,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('FATAL: [GSO901]', $stderr);
    }

    #[Test]
    public function parse_argv_keeps_non_numeric_threshold_value_for_run_to_validate(): void
    {
        // C3: a typo'd `--min-endpoint-coverage=eighty` must reach run() so
        // the user sees a single WARNING/FATAL message. Pre-fix, parseArgv
        // dropped the value silently and the gate was disabled invisibly.
        $opts = CoverageMergeCommand::parseArgv([
            '--spec-base-path=/tmp/spec',
            '--min-coverage=endpoint=eighty',
        ]);

        $this->assertSame('eighty', $opts['min_endpoint_coverage']);
    }

    #[Test]
    public function exits_two_when_output_file_write_fails(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        // file_put_contents() === false when the parent dir does not exist
        // and isn't created. /proc/0 is unwritable on Linux; on macOS the
        // path simply doesn't exist. Either way `file_put_contents` fails
        // closed.
        $unwritable = '/proc/0/forbidden/coverage-report.md';

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $unwritable,
            'cleanup' => true,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Failed to write Markdown report', $stderr);
    }

    #[Test]
    public function merges_strict_required_observations_across_workers_in_warn_mode(): void
    {
        $this->writeStrictRequiredWorkerSidecar('1', ['expires', 'signed_url', 'url']);
        $this->writeStrictRequiredWorkerSidecar('2', ['expires', 'signed_url', 'url']);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'strict_required' => 'warn',
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Required] WARNING', $stderr);
        $this->assertStringContainsString('PUT /signed-url', $stderr);
    }

    #[Test]
    public function merge_fails_with_exit_one_in_strict_required_fail_mode_on_drift(): void
    {
        $this->writeStrictRequiredWorkerSidecar('1', ['expires', 'signed_url', 'url']);
        $this->writeStrictRequiredWorkerSidecar('2', ['expires', 'signed_url', 'url']);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'strict_required' => 'fail',
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Required] FATAL', $stderr);
    }

    #[Test]
    public function merges_strict_additional_properties_findings_in_warn_mode(): void
    {
        $this->writeStrictAdditionalPropertiesWorkerSidecar('1', ['/trace_id' => 'trace_id']);
        $this->writeStrictAdditionalPropertiesWorkerSidecar('2', ['/trace_id' => 'trace_id']);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $message): null => null,
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['strict-additional-properties'],
            'strict_additional_properties' => 'warn',
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Additional Properties] WARNING', $stderr);
        $this->assertStringContainsString('/trace_id', $stderr);
        $this->assertStringContainsString('observed in 2 response(s)', $stderr);
    }

    #[Test]
    public function strict_additional_properties_fail_mode_exits_one_on_findings(): void
    {
        $this->writeStrictAdditionalPropertiesWorkerSidecar('1', ['/trace_id' => 'trace_id']);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $message): null => null,
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['strict-additional-properties'],
            'strict_additional_properties' => 'fail',
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Additional Properties] FATAL', $stderr);
    }

    #[Test]
    public function strict_additional_properties_fail_runs_when_requested_specs_have_no_coverage_results(): void
    {
        $this->writeStrictAdditionalPropertiesWorkerSidecar('1', ['/trace_id' => 'trace_id']);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $message): null => null,
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'strict_additional_properties' => 'fail',
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Additional Properties] FATAL', $stderr);
        $this->assertStringContainsString('/trace_id', $stderr);
    }

    /**
     * Issue #725: a worker whose own `strict.*` setting is off leaves the half
     * out of its sidecar. Worker 1 recorded both halves and found nothing, so
     * only the missing worker can produce the message or the exit code.
     *
     * @param array{strict_required?: string, strict_additional_properties?: string} $gate
     */
    #[Test]
    #[DataProvider('provideA_strict_gate_reports_workers_that_did_not_recordCases')]
    public function a_strict_gate_reports_workers_that_did_not_record(
        array $gate,
        int $expectedExit,
        string $expectedMessage,
    ): void {
        $this->writeStrictAdditionalPropertiesWorkerSidecar('1', []);
        $coverageOnly = new OpenApiCoverageTracker();
        $coverageOnly->recordResponseOn(
            'strict-additional-properties',
            'GET',
            '/users',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '2', self::coverageOnlySidecar($coverageOnly->exportStateOn()));

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $message): null => null,
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['strict-additional-properties'],
            ...$gate,
            'cleanup' => true,
        ]);

        $this->assertSame($expectedExit, $exit, $stderr);
        $this->assertStringContainsString($expectedMessage, $stderr);
    }

    #[Test]
    public function merge_passes_in_off_mode_even_when_drift_exists(): void
    {
        $this->writeStrictRequiredWorkerSidecar('1', ['expires', 'signed_url', 'url']);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('[OpenAPI Strict Required]', $stderr);
    }

    #[Test]
    public function merge_rejects_unknown_strict_required_value_with_exit_two(): void
    {
        $this->writeStrictRequiredWorkerSidecar('1', ['expires', 'signed_url', 'url']);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'strict_required' => 'loud',
            'cleanup' => true,
        ]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Required] FATAL: [GSO901]', $stderr);
    }

    #[Test]
    public function strict_required_emits_unresolved_groups_note_in_warn_mode(): void
    {
        // The merge CLI's unresolved-groups NOTE branch must surface
        // observations that have no matching response schema. Without this
        // pin, a refactor of evaluateStrictRequiredGate() could drop the
        // analyse()['unresolved'] read and the user would no longer be
        // told why no drift block appeared.
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
        // GET on /signed-url has no schema in the fixture (only PUT does)
        // — the observation cannot be resolved against any spec response.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'under-described',
            'GET',
            '/signed-url',
            '200',
            'application/json',
            schemaValidated: true,
        );
        StrictRequiredTracker::current()->recordOn(
            'under-described',
            'GET',
            '/signed-url',
            '200',
            'application/json',
            ['/' => ['expires']],
        );
        $envelope = CoverageSidecarEnvelope::build(
            OpenApiCoverageTracker::current()->exportStateOn(),
            StrictRequiredTracker::current()->exportStateOn(),
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', $envelope);
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'strict_required' => 'warn',
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit, "stderr: {$stderr}");
        $this->assertStringContainsString('[OpenAPI Strict Required] NOTE', $stderr);
        $this->assertStringContainsString('GET /signed-url', $stderr);
        // No drift was detected — only the unresolved NOTE should appear.
        $this->assertStringNotContainsString('[OpenAPI Strict Required] WARNING', $stderr);
    }

    #[Test]
    public function strict_required_emits_unwalkable_pointers_note_in_warn_mode(): void
    {
        // Issue #888: the sequential run prints a NOTE for observations under
        // anyOf / oneOf; the merge CLI must print the same NOTE so parallel
        // runs do not hide the exclusion.
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
        OpenApiCoverageTracker::current()->recordResponseOn(
            'under-described',
            'GET',
            '/either-shape',
            '200',
            'application/json',
            schemaValidated: true,
        );
        StrictRequiredTracker::current()->recordOn(
            'under-described',
            'GET',
            '/either-shape',
            '200',
            'application/json',
            ['/' => ['a']],
        );
        $envelope = CoverageSidecarEnvelope::build(
            OpenApiCoverageTracker::current()->exportStateOn(),
            StrictRequiredTracker::current()->exportStateOn(),
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', $envelope);
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'strict_required' => 'warn',
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit, "stderr: {$stderr}");
        $this->assertStringContainsString(
            '[OpenAPI Strict Required] NOTE: 1 observation pointer(s) landed on disjunction (anyOf/oneOf) schema nodes;',
            $stderr,
        );
        $this->assertStringContainsString('under-described :: GET /either-shape :: 200:application/json:/ (anyOf at <root>)', $stderr);
        $this->assertStringNotContainsString('[OpenAPI Strict Required] WARNING', $stderr);
    }

    #[Test]
    public function strict_required_fail_appends_block_to_github_step_summary(): void
    {
        // The merge CLI must surface drift to $GITHUB_STEP_SUMMARY so a CI
        // user reading the run summary tab sees the FATAL block. Without
        // this pin a refactor that drops the github_step_summary argument
        // from evaluateStrictRequiredGate() would regress silently.
        $this->writeStrictRequiredWorkerSidecar('1', ['expires', 'signed_url', 'url']);

        $githubSummary = $this->outputFile . '.github-summary.md';

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'github_step_summary' => $githubSummary,
            'strict_required' => 'fail',
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $contents = (string) file_get_contents($githubSummary);
        $this->assertStringContainsString(':rotating_light: FATAL OpenAPI strict_required drift', $contents);
        $this->assertStringContainsString('PUT /signed-url', $contents);

        @unlink($githubSummary);
    }

    #[Test]
    public function strict_required_warn_appends_warning_block_to_github_step_summary(): void
    {
        // Pin the warn-mode block label too — the heading swap (rotating_light
        // vs warning) lives in OpenApiCoverageExtension::appendGithub… and
        // changing it accidentally would mislead CI users about severity.
        $this->writeStrictRequiredWorkerSidecar('1', ['expires', 'signed_url', 'url']);

        $githubSummary = $this->outputFile . '.github-summary.md';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'github_step_summary' => $githubSummary,
            'strict_required' => 'warn',
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $contents = (string) file_get_contents($githubSummary);
        $this->assertStringContainsString(':warning: OpenAPI strict_required drift', $contents);

        @unlink($githubSummary);
    }

    #[Test]
    public function strict_required_fail_writes_all_coverage_outputs_before_aborting(): void
    {
        // Pin the documented "render report first, assert gate second"
        // contract: a strict_required=fail drift must NOT suppress the
        // coverage outputs users rely on for triage. A future refactor that
        // re-orders evaluateStrictRequiredGate() ahead of writeReports() /
        // appendGithubStepSummary() must fail this test.
        $this->writeStrictRequiredWorkerSidecar('1', ['expires', 'signed_url', 'url']);
        $this->writeStrictRequiredWorkerSidecar('2', ['expires', 'signed_url', 'url']);

        $junitOutput = $this->outputFile . '.junit.xml';
        $jsonOutput = $this->outputFile . '.json';
        $htmlOutput = $this->outputFile . '.html';
        $githubSummary = $this->outputFile . '.github-summary.md';

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'junit_output' => $junitOutput,
            'json_output' => $jsonOutput,
            'html_output' => $htmlOutput,
            'github_step_summary' => $githubSummary,
            'strict_required' => 'fail',
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Required] FATAL', $stderr);

        // Every configured coverage output must exist and contain the
        // endpoint that triggered the drift — proving the renderer ran
        // before the gate decided to fail.
        foreach ([$this->outputFile, $junitOutput, $jsonOutput, $htmlOutput, $githubSummary] as $path) {
            $this->assertFileExists($path, "coverage output {$path} must be written before strict gate aborts");
            $this->assertStringContainsString('PUT /signed-url', (string) file_get_contents($path), "expected PUT /signed-url in {$path}");
        }

        // The GH step summary must also carry the strict_required FATAL
        // block, not just the coverage Markdown — covered separately below.

        @unlink($junitOutput);
        @unlink($jsonOutput);
        @unlink($htmlOutput);
        @unlink($githubSummary);
    }

    #[Test]
    public function fail_mode_exits_non_zero_when_no_worker_recorded_strict_observations(): void
    {
        // A CI that opted into --strict-required=fail must NOT silently pass
        // when every worker recorded but none saw a response to observe.
        // The gate cannot evaluate the contract, and that's a fail-loud
        // condition — symmetric with the threshold gate's "no contract test
        // coverage was recorded" guard at run() L296.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'under-described',
            'PUT',
            '/signed-url',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', CoverageSidecarEnvelope::build(
            OpenApiCoverageTracker::current()->exportStateOn(),
            (new StrictRequiredTracker())->exportStateOn(),
        ));
        OpenApiCoverageTracker::current()->resetOn();

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'strict_required' => 'fail',
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Required] FATAL: [GSO417]', $stderr);
        $this->assertStringContainsString('no worker recorded', $stderr);
    }

    #[Test]
    public function warn_mode_passes_with_a_warning_when_no_worker_recorded_strict_observations(): void
    {
        // Warn mode tolerates "no observations" because the user opted out
        // of fail-fast, but says the gate saw no worker (issue #725).
        OpenApiCoverageTracker::current()->recordResponseOn(
            'under-described',
            'PUT',
            '/signed-url',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));
        OpenApiCoverageTracker::current()->resetOn();

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'strict_required' => 'warn',
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('[OpenAPI Strict Required] FATAL', $stderr);
        $this->assertStringContainsString('[OpenAPI Strict Required] WARNING: [GSO417] 1 of 1 worker sidecar(s)', $stderr);
        $this->assertStringContainsString('cannot be evaluated', $stderr);
    }

    #[Test]
    public function merge_tolerates_mixed_v1_and_v2_sidecars(): void
    {
        // Worker A: coverage-only envelope (no strictRequired half).
        // Simulates a worker still on an older library version during an
        // upgrade window — coverage merges; strict_required half is absent.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'under-described',
            'GET',
            '/users/{id}',
            '200',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));
        OpenApiCoverageTracker::current()->resetOn();

        // Worker B: v2 envelope with drift-inducing observations.
        $this->writeStrictRequiredWorkerSidecar('2', ['expires', 'signed_url', 'url']);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['under-described'],
            'output_file' => $this->outputFile,
            'strict_required' => 'warn',
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Required] WARNING', $stderr);
        // Coverage from worker A must still be merged.
        $contents = (string) file_get_contents($this->outputFile);
        $this->assertStringContainsString('GET /users/{id}', $contents);
    }

    #[Test]
    public function parse_argv_accepts_strict_required_flag(): void
    {
        $opts = CoverageMergeCommand::parseArgv(['--strict-required=run=warn']);
        $this->assertSame('warn', $opts['strict_required'] ?? null);
    }

    #[Test]
    public function parse_argv_accepts_strict_additional_properties_flag(): void
    {
        $options = CoverageMergeCommand::parseArgv(['--strict-additional-properties=run=fail']);
        $this->assertSame('fail', $options['strict_additional_properties'] ?? null);
    }

    #[Test]
    public function parse_argv_accepts_baseline_file_flag(): void
    {
        $opts = CoverageMergeCommand::parseArgv(['--baseline=violations=gesso-baseline.json']);
        $this->assertSame('gesso-baseline.json', $opts['baseline_file'] ?? null);
    }

    #[Test]
    public function merges_baseline_halves_across_workers_and_writes_the_union(): void
    {
        // Issue #417: two generation-mode workers stage overlapping
        // fingerprint sets; the merge must write their union exactly once,
        // deterministically (presence-only collapse + sorted render).
        $shared = $this->baselineFingerprint('POST', '/v1/pets', '/name');
        $this->writeBaselineWorkerSidecar('1', [
            $this->baselineFingerprint('GET', '/v1/pets', '/data/*/id'),
            $shared,
        ]);
        $this->writeBaselineWorkerSidecar('2', [
            $shared,
            $this->baselineFingerprint('GET', '/v1/pets/{petId}', '/tag'),
        ]);

        $baselinePath = dirname($this->sidecarDir) . '/gesso-baseline.json';
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'baseline_file' => $baselinePath,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Baseline written: 3 violation(s)', $stderr);
        $merged = ViolationBaselineFile::read($baselinePath);
        $this->assertSame(3, $merged->count());
        $this->assertTrue($merged->contains($shared));
        $this->assertSame([], $this->sidecars(), 'successful merge must still clean up sidecars');

        @unlink($baselinePath);
    }

    #[Test]
    public function a_baseline_merge_under_an_agent_warns_and_counts_the_entries_on_the_summary_line(): void
    {
        $kept = $this->baselineFingerprint('GET', '/v1/pets', '/data/*/id');
        $this->writeBaselineWorkerSidecar('1', [$kept]);
        $this->writeBaselineWorkerSidecar('2', [$this->baselineFingerprint('GET', '/v1/pets/{petId}', '/tag')]);
        $baselinePath = dirname($this->sidecarDir) . '/gesso-baseline.json';
        $before = new ViolationBaseline();
        $before->add($kept);
        ViolationBaselineFile::write($baselinePath, $before);
        AgentEnvironment::assume(true);

        $stdout = '';
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'baseline_file' => $baselinePath,
            'console_output' => 'summary',
        ]);
        @unlink($baselinePath);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString(
            "[Gesso] Baseline written: 2 violation(s) → {$baselinePath}\n"
            . "[Gesso] WARNING: a coding agent regenerated the violation baseline {$baselinePath}: 1 entry added (1 -> 2 entries, 0 removed).\n"
            . "  Each added entry turns a failing contract check into a known violation:\n"
            . "  + [petstore-3.0] GET /v1/pets/{petId} status=200 content-type=application/json response.body instance_path=/tag keyword=type\n",
            $stderr,
        );
        $this->assertStringContainsString(', 2 violation baseline entries hit, gate off', $stdout);
    }

    #[Test]
    public function a_baseline_merge_without_an_agent_neither_warns_nor_counts_entries(): void
    {
        $this->writeBaselineWorkerSidecar('1', [$this->baselineFingerprint('GET', '/v1/pets', '/data/*/id')]);
        $baselinePath = dirname($this->sidecarDir) . '/gesso-baseline.json';

        $stdout = '';
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'baseline_file' => $baselinePath,
            'console_output' => 'summary',
        ]);
        @unlink($baselinePath);

        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('coding agent', $stderr);
        $this->assertStringNotContainsString('baseline entr', $stdout);
    }

    #[Test]
    public function an_agent_baseline_merge_missing_sidecar_halves_does_not_warn(): void
    {
        $this->writeBaselineWorkerSidecar('1', [$this->baselineFingerprint('GET', '/v1/pets', '/data/*/id')]);
        $this->writeSidecar('2', 'GET', '/v1/pets', '200');
        $baselinePath = dirname($this->sidecarDir) . '/gesso-baseline.json';
        AgentEnvironment::assume(true);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'baseline_file' => $baselinePath,
        ]);

        $this->assertSame(1, $exit);
        $this->assertFileDoesNotExist($baselinePath);
        $this->assertStringNotContainsString('coding agent', $stderr);
    }

    #[Test]
    public function empty_baseline_union_still_writes_a_baseline_file(): void
    {
        // A clean contract legitimately produces zero fingerprints; the
        // merge must still write the (empty) file so enforcement config
        // pointing at baseline_file keeps loading.
        $this->writeBaselineWorkerSidecar('1', []);

        $baselinePath = dirname($this->sidecarDir) . '/gesso-baseline.json';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static fn(string $msg): null => null,
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'baseline_file' => $baselinePath,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame(0, ViolationBaselineFile::read($baselinePath)->count());

        @unlink($baselinePath);
    }

    /**
     * Issue #863: a worker that ran a process-isolated test, or one too old
     * to say, would leave the union without those tests' violations.
     */
    #[Test]
    #[DataProvider('provideA_worker_that_missed_process_isolated_tests_refuses_the_merged_baselineCases')]
    public function a_worker_that_missed_process_isolated_tests_refuses_the_merged_baseline(false|string $separateProcess, string $expected): void
    {
        $this->writeBaselineWorkerSidecar('1', [$this->baselineFingerprint('GET', '/v1/pets', '/data/*/id')]);
        $this->writeBaselineWorkerSidecar('2', [], $separateProcess);
        $baselinePath = dirname($this->sidecarDir) . '/gesso-baseline.json';
        file_put_contents($baselinePath, 'committed');
        $stderr = '';

        $exit = $this->runMerge(['specs' => ['petstore-3.0'], 'baseline_file' => $baselinePath], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString($expected, $stderr);
        $this->assertSame('committed', file_get_contents($baselinePath));
        $this->assertCount(2, $this->sidecars(), 'the sidecars survive for a retry');
        @unlink($baselinePath);
    }

    #[Test]
    public function a_non_string_separate_process_is_an_invalid_sidecar(): void
    {
        $this->writeBaselineWorkerSidecar('1', [], null);
        $path = $this->sidecars()[0];
        $payload = json_decode((string) file_get_contents($path), true);
        $payload['baseline']['separateProcess'] = 1;
        file_put_contents($path, json_encode($payload));
        $stderr = '';

        $exit = $this->runMerge(['specs' => ['petstore-3.0'], 'baseline_file' => dirname($this->sidecarDir) . '/gesso-baseline.json'], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('field "separateProcess" must be a string or null', $stderr);
    }

    #[Test]
    public function exits_one_when_baseline_file_requested_but_a_sidecar_lacks_baseline_data(): void
    {
        // Worker 1 staged baseline data, worker 2 did not (non-generation
        // or pre-#417 library). The union would be an incomplete baseline —
        // exactly the hazard the sequential path refuses partial runs for —
        // so the merge must fail loudly and keep the sidecars for a retry.
        $this->writeBaselineWorkerSidecar('1', [
            $this->baselineFingerprint('GET', '/v1/pets', '/data/*/id'),
        ]);
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'POST',
            '/v1/pets',
            '201',
            'application/json',
            schemaValidated: true,
        );
        CoverageSidecarWriter::write($this->sidecarDir, '2', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));
        OpenApiCoverageTracker::current()->resetOn();

        $baselinePath = dirname($this->sidecarDir) . '/gesso-baseline.json';
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'baseline_file' => $baselinePath,
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO416]', $stderr);
        $this->assertStringContainsString('1 of 2 sidecar(s) carry no baseline data', $stderr);
        $this->assertFileDoesNotExist($baselinePath, 'an incomplete union must never be written');
        $this->assertCount(2, $this->sidecars(), 'failure must preserve sidecars for a corrected retry');
    }

    #[Test]
    public function exits_one_when_baseline_data_present_but_baseline_file_flag_missing(): void
    {
        // The workers demoted their failures on the promise that the merge
        // writes the baseline; dropping the staged data because the flag
        // was forgotten would hide every violation silently.
        $this->writeBaselineWorkerSidecar('1', [
            $this->baselineFingerprint('GET', '/v1/pets', '/data/*/id'),
        ]);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'cleanup' => true,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--baseline="violations=…" was not given', $stderr);
        $this->assertCount(1, $this->sidecars(), 'failure must preserve sidecars for a corrected retry');
    }

    #[Test]
    public function exits_one_when_baseline_file_requested_but_no_sidecars_exist(): void
    {
        $baselinePath = dirname($this->sidecarDir) . '/gesso-baseline.json';
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'baseline_file' => $baselinePath,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO416] ', $stderr);
        $this->assertFileDoesNotExist($baselinePath);
    }

    #[Test]
    public function strict_additional_properties_fail_exits_one_when_no_sidecars_exist(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $message): null => null,
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['strict-additional-properties'],
            'strict_additional_properties' => 'fail',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[OpenAPI Strict Additional Properties] FATAL: [GSO417]', $stderr);
        $this->assertStringContainsString('no sidecars were found', $stderr);
    }

    #[Test]
    public function exits_two_when_merged_baseline_write_fails(): void
    {
        $this->writeBaselineWorkerSidecar('1', [
            $this->baselineFingerprint('GET', '/v1/pets', '/data/*/id'),
        ]);

        // A directory at the destination path makes the write fail.
        $baselinePath = dirname($this->sidecarDir) . '/baseline-as-dir';
        mkdir($baselinePath, 0o755, recursive: true);

        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'baseline_file' => $baselinePath,
            'cleanup' => true,
        ]);

        @rmdir($baselinePath);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO010]', $stderr);
        $this->assertStringContainsString('Could not write baseline file', $stderr);
        $this->assertCount(1, $this->sidecars(), 'failure must preserve sidecars for a corrected retry');
    }

    #[Test]
    public function run_isolates_from_a_pre_installed_locator_instance(): void
    {
        // Issue #229: the merge command constructs its own tracker
        // instances in run() and installs them via setCurrent(). The
        // computed report and the strict_required gate MUST read from
        // those local instances, not from whatever was installed in the
        // process-global locator before run() started. A regression that
        // accidentally reuses ::current() (or skips the local install)
        // would silently leak the orphan's state into the report.
        //
        // We pre-install a sentinel coverage tracker with a recording for
        // a route that doesn't exist in the sidecars below, then assert
        // the rendered report doesn't surface the sentinel route.
        $sentinel = new OpenApiCoverageTracker();
        $sentinel->recordResponseOn(
            'petstore-3.0',
            'DELETE',
            '/v1/pets/{petId}',
            '204',
            null,
            schemaValidated: true,
        );
        OpenApiCoverageTracker::resetCurrent();
        OpenApiCoverageTracker::setCurrent($sentinel);

        // Sidecar covers a completely different route.
        $workerTracker = new OpenApiCoverageTracker();
        $workerTracker->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        $envelope = CoverageSidecarEnvelope::build(
            $workerTracker->exportStateOn(),
            (new StrictRequiredTracker())->exportStateOn(),
        );
        CoverageSidecarWriter::write($this->sidecarDir, 'iso', $envelope);

        $stdout = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
        );
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit);
        $contents = (string) file_get_contents($this->outputFile);
        $this->assertStringContainsString('GET /v1/pets', $contents);
        // The sentinel's DELETE route must not appear as a covered row in
        // the report (it would only appear if its state leaked through the
        // merge command's tracker). Spec declares DELETE /v1/pets/{petId};
        // when uncovered it has no row marked Validated. Assert: the row
        // exists in the spec-declared rendering but no "covered" marker
        // for it.
        $this->assertStringNotContainsString(
            'DELETE /v1/pets/{petId} | ✅',
            $contents,
            'sentinel observation must not be merged into the rendered report',
        );

        // Locator slot must point at the local instance the command
        // installed, not the sentinel that pre-existed.
        $this->assertNotSame($sentinel, OpenApiCoverageTracker::current());
    }

    #[Test]
    public function parse_argv_reads_the_config_flag(): void
    {
        $this->assertSame('x/gesso.php', CoverageMergeCommand::parseArgv(['--config=x/gesso.php'])['config'] ?? null);
    }

    #[Test]
    public function options_default_from_gesso_php_relative_to_the_file(): void
    {
        $this->writeConfig();
        $this->recordOneWorker();

        $exit = (new CoverageMergeCommand(stdoutWriter: static fn(string $msg): null => null, stderrWriter: static fn(string $msg): null => null))
            ->run(['config' => $this->configPath()]);

        $this->assertSame(0, $exit);
        // `report_output.markdown` and `sidecar_dir` are relative in the
        // file: they resolve against its directory, not the cwd.
        $this->assertFileExists($this->outputFile);
        $this->assertStringContainsString('GET /v1/pets', (string) file_get_contents($this->outputFile));
        $this->assertSame(['/api'], OpenApiSpecLoader::getStripPrefixes());
    }

    #[Test]
    public function explicit_flags_win_over_gesso_php(): void
    {
        $this->writeConfig("'min_coverage' => ['response' => 100, 'strict' => true],");
        $this->recordOneWorker();
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static fn(string $msg): null => null,
        );

        // The file alone fails the strict 100% response gate ...
        $this->assertSame(1, $command->run(['config' => $this->configPath(), 'cleanup' => false]));
        // ... an explicit threshold on the command line wins over it.
        $this->assertSame(0, $command->run(['config' => $this->configPath(), 'min_response_coverage' => 0.0]));
    }

    #[Test]
    public function an_invalid_gesso_php_is_fatal_with_exit_two(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $this->assertSame(2, $command->run(['config' => $this->configPath()]));
        $this->assertStringContainsString('[Gesso] FATAL: [GSO010]', $stderr);
        $this->assertStringContainsString($this->configPath(), $stderr);

        $stderr = '';
        file_put_contents($this->configPath(), "<?php return ['coverage' => ['sidecar_directory' => 'x']];\n");
        $this->assertSame(2, $command->run(['config' => $this->configPath()]));
        $this->assertStringContainsString('coverage.sidecar_directory', $stderr);

        $stderr = '';
        $this->assertSame(2, $command->run(['config' => '']));
        $this->assertStringContainsString('--config must name a gesso.php file', $stderr);
    }

    #[Test]
    public function an_explicit_format_keeps_the_primary_report_off_the_configured_markdown_path(): void
    {
        $this->writeConfig();
        $this->recordOneWorker();
        $stdout = '';

        $exit = (new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
            stderrWriter: static fn(string $msg): null => null,
        ))->run(['config' => $this->configPath(), 'format' => 'json']);

        $this->assertSame(0, $exit);
        $this->assertFileDoesNotExist($this->outputFile);
        $this->assertIsArray(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function the_violation_baseline_defaults_from_gesso_php_only_on_a_generation_run(): void
    {
        // `baseline.violations` is what the workers enforce against; an
        // ordinary merge must not treat it as a request to write the union.
        $this->writeConfig('', "'baseline' => ['violations' => 'baseline.json'],");
        $this->recordOneWorker();

        $stderr = '';
        $exit = (new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        ))->run(['config' => $this->configPath()]);

        $this->assertSame(0, $exit, $stderr);
        $this->assertFileDoesNotExist(dirname($this->sidecarDir) . '/baseline.json');
        // Issue #740: the configured file is not opened (it does not exist
        // here), but the skipped evaluation is visible.
        $this->assertStringContainsString('[Gesso] NOTE: violation-baseline stale evaluation is skipped because 1 of 1 worker sidecar(s) carry no violation-baseline hit data', $stderr);
    }

    #[Test]
    public function violation_baseline_entries_no_worker_hit_fail_the_merge_and_keep_the_sidecars(): void
    {
        // Issue #740: each worker only sees its share of the suite, so only
        // the union of the hits can tell which entry no longer occurs.
        $this->writeEnforcementConfig('fail');
        $this->writeHitsSidecar('1', [$this->entryA()]);
        $this->writeHitsSidecar('2', [$this->entryB()]);
        $summary = dirname($this->sidecarDir) . '/step-summary.md';

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath(), 'github_step_summary' => $summary], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] baseline: 3 entries, 2 hit, 1 stale (removable).', $stderr);
        $this->assertStringContainsString("[Gesso] FATAL: [GSO414] 1 baseline entry(ies) no longer occurred and can be removed from the baseline file:\n  - " . $this->entryC()->describe() . "\n", $stderr);
        $this->assertStringNotContainsString($this->entryA()->describe(), $stderr);
        $this->assertCount(2, $this->sidecars(), 'a failed stale gate keeps the sidecars for a re-merge');
        $this->assertStringContainsString($this->entryC()->describe(), (string) file_get_contents($summary));
        $this->assertStringContainsString('no longer occurred and the merge failed (baseline_stale=fail)', (string) file_get_contents($summary));
        @unlink($summary);
    }

    #[Test]
    public function violation_baseline_stale_entries_are_a_note_by_default(): void
    {
        $this->writeEnforcementConfig();
        $this->writeHitsSidecar('1', [$this->entryA(), $this->entryB()]);
        $this->writeHitsSidecar('2', [$this->entryA()]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] baseline: 3 entries, 2 hit, 1 stale (removable).', $stderr);
        $this->assertStringContainsString('[Gesso] NOTE: [GSO414] 1 baseline entry(ies) no longer occurred', $stderr);
        $this->assertSame([], $this->sidecars());
    }

    #[Test]
    public function violation_baseline_stale_off_prints_only_the_counts(): void
    {
        $this->writeEnforcementConfig('off');
        $this->writeHitsSidecar('1', [$this->entryA()]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString("[Gesso] baseline: 3 entries, 1 hit.\n", $stderr);
        $this->assertStringNotContainsString('no longer occurred', $stderr);
    }

    #[Test]
    public function the_violation_stale_flag_overrides_the_configured_mode(): void
    {
        $this->writeEnforcementConfig('note');
        $this->writeHitsSidecar('1', [$this->entryA()]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath(), ...CoverageMergeCommand::parseArgv(['--baseline-stale=violations=fail'])], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO414] 2 baseline entry(ies) no longer occurred', $stderr);
    }

    #[Test]
    public function violation_baseline_with_every_entry_hit_passes(): void
    {
        $this->writeEnforcementConfig('fail');
        $this->writeHitsSidecar('1', [$this->entryA(), $this->entryC()]);
        $this->writeHitsSidecar('2', [$this->entryB(), $this->baselineFingerprint('GET', '/v1/pets', '/not-in-the-file')]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] baseline: 3 entries, 3 hit, 0 stale (removable).', $stderr);
    }

    /** @param array<string, mixed> $override */
    #[Test]
    #[DataProvider('provideA_worker_that_cannot_prove_staleness_skips_the_violation_stale_gateCases')]
    public function a_worker_that_cannot_prove_staleness_skips_the_violation_stale_gate(array $override, string $note): void
    {
        $this->writeEnforcementConfig('fail');
        $this->writeHitsSidecar('1', [$this->entryA()]);
        $this->writeHitsSidecar('2', [$this->entryB()], static fn(array $half): array => [...$half, ...$override]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString($note, $stderr);
        $this->assertStringNotContainsString('no longer occurred', $stderr);
    }

    #[Test]
    public function named_shards_are_evaluated_when_the_shard_count_is_expected(): void
    {
        $this->writeEnforcementConfig('fail');
        $this->writeHitsSidecar('a', [$this->entryA()], static fn(array $half): array => [...$half, 'shard' => 'a']);
        $this->writeHitsSidecar('b', [$this->entryB()], static fn(array $half): array => [...$half, 'shard' => 'b']);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath(), 'expect_sidecars' => 2], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('1 stale (removable)', $stderr);
    }

    #[Test]
    public function a_worker_without_hit_data_skips_the_violation_stale_gate(): void
    {
        $this->writeEnforcementConfig('fail');
        $this->recordOneWorker();
        $this->writeHitsSidecar('2', [$this->entryA()]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] NOTE: violation-baseline stale evaluation is skipped because 1 of 2 worker sidecar(s) carry no violation-baseline hit data', $stderr);
    }

    #[Test]
    public function hits_without_a_configured_violation_baseline_are_noted(): void
    {
        $this->writeConfig();
        $this->writeHitsSidecar('1', [$this->entryA()]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] NOTE: 1 of 1 worker sidecar(s) staged violation-baseline hits but the merge has no baseline to compare them with', $stderr);
    }

    #[Test]
    public function an_unreadable_sidecar_exits_two_ahead_of_a_shard_count_mismatch(): void
    {
        // CLI exit codes are a compatibility surface: the I/O failure (2)
        // wins over the failed --expect-sidecars gate (1), as before sidecars
        // were read one at a time.
        $this->recordOneWorker();
        $broken = $this->sidecarDir . '/' . CoverageSidecarWriter::FILENAME_PREFIX . 'broken-1' . CoverageSidecarWriter::FILENAME_SUFFIX;
        file_put_contents($broken, '{not json');
        chmod($broken, 0o644);

        $stderr = '';
        $exit = $this->runMerge(['expect_sidecars' => 3], $stderr);

        $this->assertSame(2, $exit, $stderr);
        $this->assertStringContainsString('[OpenAPI Coverage] FATAL: [GSO010] failed to decode sidecar', $stderr);
        $this->assertStringNotContainsString('expected 3 sidecar(s)', $stderr);
    }

    #[Test]
    public function an_unreadable_violation_baseline_exits_two_and_keeps_the_sidecars(): void
    {
        $this->writeConfig('', "'baseline' => ['violations' => 'missing-baseline.json'],");
        $this->writeHitsSidecar('1', [$this->entryA()]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(2, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO010] baseline.violations could not be loaded:', $stderr);
        $this->assertCount(1, $this->sidecars());
    }

    #[Test]
    public function the_violation_stale_flag_without_a_violation_baseline_is_a_usage_error(): void
    {
        $this->writeConfig();
        $this->recordOneWorker();

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath(), ...CoverageMergeCommand::parseArgv(['--baseline-stale=violations=fail'])], $stderr);

        $this->assertSame(2, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO901] baseline_stale.violations (or --baseline-stale="violations=…") is set but no `baseline.violations` is configured', $stderr);
    }

    #[Test]
    public function an_unknown_violation_stale_mode_is_a_usage_error(): void
    {
        $this->writeEnforcementConfig();
        $this->recordOneWorker();

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath(), ...CoverageMergeCommand::parseArgv(['--baseline-stale=violations=sometimes'])], $stderr);

        $this->assertSame(2, $exit, $stderr);
        $this->assertStringContainsString("[Gesso] FATAL: [GSO901] Unknown baseline_stale value 'sometimes'", $stderr);
    }

    #[Test]
    public function a_configured_violation_stale_mode_without_a_violation_baseline_is_a_usage_error(): void
    {
        // Mirrors the extension, which refuses the same gesso.php.
        $this->writeConfig('', "'baseline_stale' => ['violations' => 'fail'],");
        $this->recordOneWorker();

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(2, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO901] baseline_stale.violations (or --baseline-stale="violations=…") is set but no `baseline.violations` is configured', $stderr);
    }

    #[Test]
    public function kept_sidecars_re_merge_after_entries_are_removed_from_the_baseline(): void
    {
        // Issue #740: the fix for a stale failure is to delete the listed
        // entries and re-run the merge on the sidecars it kept.
        $this->writeEnforcementConfig('fail');
        $this->writeHitsSidecar('1', [$this->entryA()]);

        $stderr = '';
        $this->assertSame(1, $this->runMerge(['config' => $this->configPath()], $stderr), $stderr);
        $this->assertStringContainsString('2 stale (removable)', $stderr);

        $this->writeBaselineFile([$this->entryA(), $this->entryC()]);
        $stderr = '';
        $this->assertSame(1, $this->runMerge(['config' => $this->configPath()], $stderr), $stderr);
        $this->assertStringContainsString('[Gesso] baseline: 2 entries, 1 hit, 1 stale (removable).', $stderr);
        $this->assertStringContainsString('  - ' . $this->entryC()->describe(), $stderr);
        $this->assertStringNotContainsString($this->entryB()->describe(), $stderr);

        $this->writeBaselineFile([$this->entryA()]);
        $stderr = '';
        $this->assertSame(0, $this->runMerge(['config' => $this->configPath()], $stderr), $stderr);
        $this->assertStringContainsString('[Gesso] baseline: 1 entries, 1 hit, 0 stale (removable).', $stderr);
        $this->assertSame([], $this->sidecars());
    }

    #[Test]
    #[DataProvider('provideAn_entry_removed_while_it_still_occurs_is_reportedCases')]
    public function an_entry_removed_while_it_still_occurs_is_reported(string $mode, int $exitAfterRemoval, ?string $report): void
    {
        // The workers hit A and not B. Deleting both from the file removes
        // B correctly, but A still occurs: the next run would fail on it.
        $this->writeEnforcementConfig($mode);
        $enforced = new ViolationBaseline();
        $enforced->add($this->entryA());
        $enforced->add($this->entryB());
        $this->writeBaselineFile([$this->entryA(), $this->entryB()]);
        $this->writeHitsSidecar('1', [$this->entryA()], enforced: $enforced);
        $stderr = '';
        $this->assertSame($mode === 'fail' ? 1 : 0, $this->runMerge(['config' => $this->configPath(), 'cleanup' => false], $stderr), $stderr);

        $this->writeBaselineFile([]);
        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame($exitAfterRemoval, $exit, $stderr);
        if ($report === null) {
            $this->assertStringNotContainsString('still occurred', $stderr);

            return;
        }
        // The path is printed as gesso.php resolved it (symlinks included).
        $this->assertStringContainsString($report, $stderr);
        $this->assertStringContainsString("baseline.json still occurred in this run and would no longer be suppressed:\n  - " . $this->entryA()->describe() . "\n", $stderr);
        $this->assertStringNotContainsString('  - ' . $this->entryB()->describe(), $stderr);
        $this->assertCount($exitAfterRemoval === 1 ? 1 : 0, $this->sidecars(), 'a failed merge keeps the sidecars');
    }

    #[Test]
    public function a_removed_entry_that_still_occurs_fails_even_when_another_worker_has_no_hit_data(): void
    {
        // The recorded hits are evidence; only the stale evaluation needs
        // every worker's share.
        $this->writeEnforcementConfig('fail');
        $this->recordOneWorker();
        $this->writeHitsSidecar('2', [$this->entryA()]);
        $this->writeBaselineFile([$this->entryB(), $this->entryC()]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString("still occurred in this run and would no longer be suppressed:\n  - " . $this->entryA()->describe() . "\n", $stderr);
        $this->assertStringContainsString('violation-baseline stale evaluation is skipped because 1 of 2 worker sidecar(s) carry no violation-baseline hit data', $stderr);
        $this->assertCount(2, $this->sidecars());
    }

    #[Test]
    public function a_named_shard_that_arrived_twice_skips_the_violation_stale_gate(): void
    {
        // --expect-sidecars counts files: a retried shard plus a missing one
        // would pass it.
        $this->writeEnforcementConfig('fail');
        $this->writeHitsSidecar('a', [$this->entryA()], static fn(array $half): array => [...$half, 'shard' => 'a']);
        $this->writeHitsSidecar('a2', [$this->entryA()], static fn(array $half): array => [...$half, 'shard' => 'a']);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath(), 'expect_sidecars' => 2], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('NOTE: stale evaluation is skipped because shard "a" arrived 2 times (a retried job?)', $stderr);
        $this->assertStringNotContainsString('no longer occurred', $stderr);
    }

    #[Test]
    public function a_baseline_entry_no_worker_enforced_skips_the_violation_stale_gate(): void
    {
        // An entry added after the workers ran was never enforced, so no
        // worker could have hit it.
        $this->writeEnforcementConfig('fail');
        $this->writeHitsSidecar('1', [$this->entryA()]);
        $this->writeHitsSidecar('2', [$this->entryB()]);
        $this->writeBaselineFile([$this->entryA(), $this->entryB(), $this->entryC(), $this->baselineFingerprint('GET', '/v1/pets', '/d')]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('NOTE: stale evaluation is skipped because a worker enforced a baseline that lacks 1 entry of ', $stderr);
        $this->assertStringNotContainsString('no longer occurred', $stderr);
    }

    /** @param Closure(array<string, mixed>): mixed $edit */
    #[Test]
    #[DataProvider('provideA_malformed_hit_half_is_an_invalid_sidecarCases')]
    public function a_malformed_hit_half_is_an_invalid_sidecar(Closure $edit): void
    {
        $this->writeEnforcementConfig();
        $this->writeHitsSidecar('1', [$this->entryA()], $edit);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('[OpenAPI Coverage] FATAL: [GSO010] invalid sidecar payload:', $stderr);
    }

    #[Test]
    public function a_violation_stale_failure_keeps_unscoped_sidecars_when_no_coverage_was_recorded(): void
    {
        $this->writeEnforcementConfig('fail');
        $this->writeHitsSidecar('1', [$this->entryA()], recordCoverage: false);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('2 stale (removable)', $stderr);
        $this->assertCount(1, $this->sidecars());

        // The kept sidecar re-merges once the file is ratcheted down.
        $this->writeBaselineFile([$this->entryA()]);
        $stderr = '';
        $this->assertSame(0, $this->runMerge(['config' => $this->configPath()], $stderr), $stderr);
    }

    #[Test]
    public function generation_and_enforcement_sidecars_in_one_merge_keep_the_generation_fatal(): void
    {
        $this->writeEnforcementConfig();
        $this->writeBaselineWorkerSidecar('1', [$this->entryA()]);
        $this->writeHitsSidecar('2', [$this->entryA()]);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('carry violation-baseline data from an GESSO_BASELINE_GENERATE run', $stderr);
    }

    #[Test]
    public function an_empty_valid_hit_half_reports_every_entry_stale(): void
    {
        $this->writeEnforcementConfig();
        $this->writeHitsSidecar('1', []);

        $stderr = '';
        $exit = $this->runMerge(['config' => $this->configPath()], $stderr);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] baseline: 3 entries, 0 hit, 3 stale (removable).', $stderr);
    }

    /**
     * Issue #856: `constrained_response` gates the merged run on validated
     * responses whose schema constrains nothing.
     */
    #[Test]
    public function a_strict_constrained_response_miss_exits_one_with_gso410(): void
    {
        [$exit, $stderr] = $this->mergeUnconstrainedWorker(['--min-coverage=constrained_response=100,strict']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString("[OpenAPI Coverage] FAIL: [GSO410] constrained response coverage 50% < threshold 100%.\n", $stderr);
    }

    #[Test]
    public function a_warn_only_constrained_response_miss_exits_zero(): void
    {
        [$exit, $stderr] = $this->mergeUnconstrainedWorker(['--min-coverage=constrained_response=100,strict=false']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[OpenAPI Coverage] WARN: [GSO410] constrained response coverage 50% < threshold 100%.', $stderr);
    }

    #[Test]
    public function a_strict_constrained_response_gate_without_sidecars_exits_one_with_gso406(): void
    {
        [$exit, $stderr] = $this->mergeUnconstrainedWorker(['--min-coverage=constrained_response=100,strict'], record: false);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FATAL: [GSO406] no contract test coverage was recorded', $stderr);
    }

    #[Test]
    public function a_malformed_strict_constrained_response_threshold_exits_two(): void
    {
        [$exit, $stderr] = $this->mergeUnconstrainedWorker(['--min-coverage=constrained_response=abc,strict']);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString("min_constrained_response_coverage='abc' is not a number", $stderr);
    }

    #[Test]
    public function the_constrained_response_threshold_defaults_from_gesso_php_and_the_flag_wins(): void
    {
        $this->writeConfig("'min_coverage' => ['constrained_response' => 100, 'strict' => true],");
        // The default fixture spec declares only typed responses, so this
        // worker validates one unconstrained row of the other spec.
        $config = (string) file_get_contents($this->configPath());
        file_put_contents($this->configPath(), str_replace("'names' => ['petstore-3.0']", "'names' => ['unconstrained-responses']", $config));
        $tracker = new OpenApiCoverageTracker();
        $tracker->recordResponseOn('unconstrained-responses', 'GET', '/empty', '200', 'application/json', schemaValidated: true);
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar($tracker->exportStateOn()));
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static fn(string $msg): null => null,
        );

        $this->assertSame(1, $command->run(['config' => $this->configPath(), 'cleanup' => false]));
        $this->assertSame(0, $command->run(['config' => $this->configPath(), ...CoverageMergeCommand::parseArgv(['--min-coverage=constrained_response=0'])]));
    }

    #[Test]
    public function no_selected_spec_is_a_usage_error(): void
    {
        $stderr = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );
        $specs = __DIR__ . '/../../fixtures/specs';

        $exit = $command->run(['spec_base_path' => $specs, 'sidecar_dir' => $this->sidecarDir]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString(
            'FATAL: [GSO901] no OpenAPI spec selected: pass --spec-name, or set spec.default in gesso.php. Documents in ' . $specs . ': ',
            $stderr,
        );
    }

    /**
     * A v10 sidecar carrying only the required coverage half.
     *
     * @param array<string, mixed> $coverageState
     *
     * @return array<string, mixed>
     */
    private static function coverageOnlySidecar(array $coverageState): array
    {
        return ['envelopeVersion' => CoverageSidecarEnvelope::ENVELOPE_VERSION, 'coverage' => $coverageState];
    }

    /**
     * Merge one worker that validated `GET /empty` (unconstrained) and
     * `GET /typed` of the unconstrained-responses fixture.
     *
     * @param list<string> $argv
     *
     * @return array{int, string}
     */
    private function mergeUnconstrainedWorker(array $argv, bool $record = true): array
    {
        if ($record) {
            $tracker = new OpenApiCoverageTracker();
            $tracker->recordResponseOn('unconstrained-responses', 'GET', '/empty', '200', 'application/json', schemaValidated: true);
            $tracker->recordResponseOn('unconstrained-responses', 'GET', '/typed', '200', 'application/json', schemaValidated: true);
            CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar($tracker->exportStateOn()));
        }

        $stderr = '';
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );
        $exit = $command->run([
            ...CoverageMergeCommand::parseArgv($argv),
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['unconstrained-responses'],
        ]);

        return [$exit, $stderr];
    }

    /**
     * Write a worker sidecar carrying an under-described drift observation:
     * a response that always returned `expires`/`signed_url`/`url` even
     * though the spec declares them optional.
     *
     * @param list<string> $alwaysPresent top-level keys present at the root
     *                                    pointer for this worker's observation
     */
    private function writeStrictRequiredWorkerSidecar(string $token, array $alwaysPresent): void
    {
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
        OpenApiCoverageTracker::current()->recordResponseOn(
            'under-described',
            'PUT',
            '/signed-url',
            '200',
            'application/json',
            schemaValidated: true,
        );
        StrictRequiredTracker::current()->recordOn(
            'under-described',
            'PUT',
            '/signed-url',
            '200',
            'application/json',
            ['/' => $alwaysPresent],
        );
        $envelope = CoverageSidecarEnvelope::build(
            OpenApiCoverageTracker::current()->exportStateOn(),
            StrictRequiredTracker::current()->exportStateOn(),
        );
        CoverageSidecarWriter::write($this->sidecarDir, $token, $envelope);
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
    }

    /**
     * @param array<string, string> $findings
     */
    private function writeStrictAdditionalPropertiesWorkerSidecar(string $token, array $findings): void
    {
        $coverage = new OpenApiCoverageTracker();
        $coverage->recordResponseOn(
            'strict-additional-properties',
            'GET',
            '/users',
            '200',
            'application/json',
            schemaValidated: true,
        );
        $strictAdditional = new StrictAdditionalPropertiesTracker();
        $strictAdditional->recordOn(
            'strict-additional-properties',
            'GET',
            '/users',
            '200',
            'application/json',
            $findings,
        );
        $envelope = CoverageSidecarEnvelope::build(
            coverageState: $coverage->exportStateOn(),
            strictRequiredState: (new StrictRequiredTracker())->exportStateOn(),
            strictAdditionalPropertiesState: $strictAdditional->exportStateOn(),
        );
        CoverageSidecarWriter::write($this->sidecarDir, $token, $envelope);
    }

    /**
     * Write a v3 worker sidecar staging baseline fingerprints (issue #417),
     * with a minimal coverage recording so the merged report stays
     * representative of a real generation-mode worker. `$separateProcess`
     * is the issue #863 key; `false` leaves it out, as an older worker does.
     *
     * @param list<ViolationFingerprint> $fingerprints
     */
    private function writeBaselineWorkerSidecar(string $token, array $fingerprints, null|false|string $separateProcess = null): void
    {
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

        $baseline = new ViolationBaseline();
        foreach ($fingerprints as $fingerprint) {
            $baseline->add($fingerprint);
        }

        $document = ViolationBaselineFile::toDocument($baseline);
        if ($separateProcess !== false) {
            $document['separateProcess'] = $separateProcess;
        }
        $envelope = CoverageSidecarEnvelope::build(
            OpenApiCoverageTracker::current()->exportStateOn(),
            StrictRequiredTracker::current()->exportStateOn(),
            $document,
        );
        CoverageSidecarWriter::write($this->sidecarDir, $token, $envelope);
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
    }

    /**
     * Configure `baseline.violations` (entries A, B, C) in gesso.php, the
     * only source of the merge's enforcement file (issue #740).
     */
    private function writeEnforcementConfig(?string $staleMode = null): void
    {
        ViolationBaselineFile::write($this->enforcedBaselinePath(), $this->enforcedBaseline());
        $stale = $staleMode === null ? '' : "'baseline_stale' => ['violations' => '{$staleMode}'],";
        $this->writeConfig('', "'baseline' => ['violations' => 'baseline.json'], {$stale}");
    }

    /** @param list<ViolationFingerprint> $entries */
    private function writeBaselineFile(array $entries): void
    {
        $baseline = new ViolationBaseline();
        foreach ($entries as $entry) {
            $baseline->add($entry);
        }
        ViolationBaselineFile::write($this->enforcedBaselinePath(), $baseline);
    }

    private function enforcedBaselinePath(): string
    {
        return dirname($this->sidecarDir) . '/baseline.json';
    }

    private function enforcedBaseline(): ViolationBaseline
    {
        $baseline = new ViolationBaseline();
        foreach ([$this->entryA(), $this->entryB(), $this->entryC()] as $entry) {
            $baseline->add($entry);
        }

        return $baseline;
    }

    private function entryA(): ViolationFingerprint
    {
        return $this->baselineFingerprint('GET', '/v1/pets', '/a');
    }

    private function entryB(): ViolationFingerprint
    {
        return $this->baselineFingerprint('GET', '/v1/pets', '/b');
    }

    private function entryC(): ViolationFingerprint
    {
        return $this->baselineFingerprint('GET', '/v1/pets', '/c');
    }

    /**
     * An enforcing worker's sidecar: the `baselineHits` half written raw so
     * the wire shape itself is pinned (issue #740).
     *
     * @param list<ViolationFingerprint> $hits
     * @param null|Closure(array<string, mixed>): mixed $edit
     */
    private function writeHitsSidecar(
        string $token,
        array $hits,
        ?Closure $edit = null,
        bool $recordCoverage = true,
        ?ViolationBaseline $enforced = null,
    ): void {
        $coverage = new OpenApiCoverageTracker();
        if ($recordCoverage) {
            $coverage->recordResponseOn('petstore-3.0', 'GET', '/v1/pets', '200', 'application/json', schemaValidated: true);
        }
        $hitSet = new ViolationBaseline();
        foreach ($hits as $hit) {
            $hitSet->add($hit);
        }
        $half = [
            'version' => 1,
            'enforced' => ViolationBaselineFile::toDocument($enforced ?? $this->enforcedBaseline()),
            'hits' => ViolationBaselineFile::toDocument($hitSet),
            'partialRun' => null,
            'incomplete' => null,
            'shard' => null,
        ];
        CoverageSidecarWriter::write($this->sidecarDir, $token, [
            ...self::coverageOnlySidecar($coverage->exportStateOn()),
            'baselineHits' => $edit === null ? $half : $edit($half),
        ]);
    }

    private function baselineFingerprint(string $method, string $path, ?string $instancePath): ViolationFingerprint
    {
        return new ViolationFingerprint(
            'petstore-3.0',
            $method,
            $path,
            '200',
            'application/json',
            'response.body',
            $instancePath,
            'type',
        );
    }

    /**
     * @param list<array{string, string, string, string}> $observations
     */
    private function writeSdkSidecar(string $token, array $observations): void
    {
        CoverageSidecarWriter::write($this->sidecarDir, $token, $this->sdkEnvelope($observations));
    }

    /**
     * @param list<array{string, string, string, string}> $observations
     *
     * @return array<string, mixed>
     */
    private function sdkEnvelope(array $observations): array
    {
        $sdk = new SdkExerciseCoverageTracker();
        foreach ($observations as [$method, $path, $status, $contentType]) {
            $sdk->recordOn('sdk-exercise-coverage', $method, $path, $status, $contentType);
        }

        return CoverageSidecarEnvelope::build(
            coverageState: (new OpenApiCoverageTracker())->exportStateOn(),
            strictRequiredState: (new StrictRequiredTracker())->exportStateOn(),
            strictAdditionalPropertiesState: (new StrictAdditionalPropertiesTracker())->exportStateOn(),
            sdkExerciseState: $sdk->exportStateOn(),
        );
    }

    /**
     * One shard's coverage sidecar, named by its token the way an
     * `GESSO_SIDECAR_TOKEN` run names it (issue #434).
     */
    /**
     * Run `a` (older) covers GET, run `b` (newer) covers POST; two sidecars each.
     */
    /**
     * One worker per recorded status key on `range-keys-overlap`, merged to JSON.
     *
     * @param list<string> $statusKeys
     *
     * @return array<string, mixed> status key => `directly_validated`
     */
    private function mergedDirectValidation(array $statusKeys): array
    {
        foreach ($statusKeys as $i => $statusKey) {
            $tracker = new OpenApiCoverageTracker();
            $tracker->recordResponseOn('range-keys-overlap', 'GET', '/widgets', $statusKey, 'application/json', schemaValidated: true);
            CoverageSidecarWriter::write($this->sidecarDir, (string) $i, self::coverageOnlySidecar($tracker->exportStateOn()));
        }

        $stdout = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
            stderrWriter: static fn(string $msg): null => null,
        );
        $this->assertSame(CoverageMergeCommand::EXIT_OK, $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['range-keys-overlap'],
            'format' => 'json',
        ]));

        $flags = [];
        foreach (self::assertMatchesPublishedSchema('coverage', $stdout)['specs']['range-keys-overlap']['endpoints'][0]['responses'] as $row) {
            $flags[$row['status_key']] = $row['directly_validated'];
        }

        return $flags;
    }

    private function writeTwoRuns(): void
    {
        touch($this->writeSidecar('1', 'GET', '/v1/pets', '200', 'a'), time() - 120);
        touch($this->writeSidecar('2', 'GET', '/v1/pets', '200', 'a'), time() - 120);
        $this->writeSidecar('1', 'POST', '/v1/pets', '201', 'b');
        $this->writeSidecar('2', 'POST', '/v1/pets', '201', 'b');
    }

    /** @param array<string, mixed> $options */
    private function runMerge(array $options, string &$stderr): int
    {
        $command = new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static fn(string $msg): null => null,
        );

        /** @phpstan-ignore argument.type (test options are a valid MergeOptions subset) */
        return $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'output_file' => $this->outputFile,
            ...$options,
        ]);
    }

    private function writeSidecar(string $token, string $method, string $path, string $status, ?string $runId = null): string
    {
        $tracker = new OpenApiCoverageTracker();
        $tracker->recordResponseOn(
            'petstore-3.0',
            $method,
            $path,
            $status,
            'application/json',
            schemaValidated: true,
        );

        return CoverageSidecarWriter::write($this->sidecarDir, $token, self::coverageOnlySidecar($tracker->exportStateOn()), $runId);
    }

    /**
     * Merge one worker's sidecar (GET /v1/pets 200) with `$options` on top.
     *
     * @param array{format?: string, output_file?: string, console_output?: string, specs?: list<string>, min_response_coverage?: string} $options
     *
     * @return array{int, string}
     */
    private function mergeOneWorker(array $options): array
    {
        OpenApiCoverageTracker::current()->recordResponseOn('petstore-3.0', 'GET', '/v1/pets', '200', 'application/json', schemaValidated: true);
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));

        $stdout = '';
        $command = new CoverageMergeCommand(
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
            stderrWriter: static fn(string $msg): null => null,
        );
        $exit = $command->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            ...$options,
        ]);

        return [$exit, $stdout];
    }

    private function configPath(): string
    {
        return dirname($this->sidecarDir) . '/gesso.php';
    }

    private function writeConfig(string $extraCoverage = '', string $extraSections = ''): void
    {
        $specs = var_export((string) realpath(__DIR__ . '/../../fixtures/specs'), true);
        file_put_contents($this->configPath(), <<<PHP
            <?php
            return [
                'spec' => ['base_path' => {$specs}, 'names' => ['petstore-3.0'], 'strip_prefixes' => ['/api']],
                'coverage' => [
                    'sidecar_dir' => 'sidecars',
                    'report_output' => ['markdown' => 'coverage-report.md'],
                    {$extraCoverage}
                ],
                {$extraSections}
            ];
            PHP);
    }

    private function recordOneWorker(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn('petstore-3.0', 'GET', '/v1/pets', '200', 'application/json', schemaValidated: true);
        CoverageSidecarWriter::write($this->sidecarDir, '1', self::coverageOnlySidecar(OpenApiCoverageTracker::current()->exportStateOn()));
    }

    /** @return list<string> */
    private function sidecars(): array
    {
        return glob($this->sidecarDir . '/*.json') ?: [];
    }
}
