<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use const E_USER_DEPRECATED;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestSuite\TestSuite;
use PHPUnit\Event\TestSuite\TestSuiteWithName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\CoverageSidecarReader;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Internal\PartialRunDecision;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\PHPUnit\TestRunCompletionTracer;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Throwable;

use function array_map;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function getmypid;
use function glob;
use function is_dir;
use function json_decode;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function posix_getppid;
use function putenv;
use function restore_error_handler;
use function rmdir;
use function set_error_handler;
use function sort;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Pins the paratest worker-mode contract on {@see CoverageReportSubscriber}:
 * when `TEST_TOKEN` is set the subscriber writes a sidecar and emits NO
 * stdout / output_file / GITHUB_STEP_SUMMARY output. When `TEST_TOKEN` is
 * unset the subscriber renders normally — sequential PHPUnit must not be
 * affected by these changes.
 */
class CoverageReportSubscriberWorkerModeTest extends TestCase
{
    private string $tmpDir = '';
    private ?string $previousTestToken;
    private ?string $previousSidecarToken;
    private false|string $previousRunId = false;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiCoverageTracker::current()->resetOn();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        Deprecations::resetForTesting();

        $this->tmpDir = sys_get_temp_dir() . '/openapi-coverage-subscriber-' . uniqid('', true);

        // Snapshot whatever TEST_TOKEN was set to (some CI runners pre-set it).
        $current = getenv('TEST_TOKEN');
        $this->previousTestToken = $current === false ? null : $current;
        putenv('TEST_TOKEN');

        $currentSidecarToken = getenv('GESSO_SIDECAR_TOKEN');
        $this->previousSidecarToken = $currentSidecarToken === false ? null : $currentSidecarToken;
        putenv('GESSO_SIDECAR_TOKEN');

        $this->previousRunId = getenv('GESSO_RUN_ID');
        putenv('GESSO_RUN_ID');
    }

    protected function tearDown(): void
    {
        if ($this->previousTestToken === null) {
            putenv('TEST_TOKEN');
        } else {
            putenv('TEST_TOKEN=' . $this->previousTestToken);
        }

        if ($this->previousSidecarToken === null) {
            putenv('GESSO_SIDECAR_TOKEN');
        } else {
            putenv('GESSO_SIDECAR_TOKEN=' . $this->previousSidecarToken);
        }
        putenv($this->previousRunId === false ? 'GESSO_RUN_ID' : 'GESSO_RUN_ID=' . $this->previousRunId);

        if (is_dir($this->tmpDir)) {
            $entries = glob($this->tmpDir . '/*') ?: [];
            foreach ($entries as $entry) {
                @unlink($entry);
            }
            @rmdir($this->tmpDir);
        }

        OpenApiCoverageTracker::current()->resetOn();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        Deprecations::resetForTesting();
        parent::tearDown();
    }

    /** @return iterable<string, array{list<string>, string, null|string, null|string}> */
    public static function provideAn_enforcing_worker_stages_its_hits_with_its_partial_reasonCases(): iterable
    {
        // A paratest worker gets the orchestrator's flags: every signal counts.
        yield 'paratest worker' => [['TEST_TOKEN=3'], '--filter, --testsuite', '--filter, --testsuite', null];
        // A named shard selects its share with --testsuite by design.
        yield 'named shard' => [['GESSO_SIDECAR_TOKEN=a'], '--filter, --testsuite', '--filter', 'a'];
        yield 'named shard by suite only' => [['GESSO_SIDECAR_TOKEN=a'], '--testsuite', null, 'a'];
        // paratest inside a shard: each worker is its own sidecar.
        yield 'paratest inside a named shard' => [['GESSO_SIDECAR_TOKEN=a', 'TEST_TOKEN=2'], '--testsuite', null, 'a/2'];
    }

    #[Test]
    public function worker_mode_writes_sidecar_and_skips_rendering(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        SdkExerciseCoverageTracker::current()->recordOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
        );
        putenv('TEST_TOKEN=4');

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: $this->tmpDir . '/coverage-report.md',
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
            junitOutput: $this->tmpDir . '/coverage.junit.xml',
            jsonOutput: $this->tmpDir . '/coverage.json',
            htmlOutput: $this->tmpDir . '/coverage.html',
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $stdout = (string) ob_get_clean();

        $this->assertSame('', $stdout, 'worker mode must not emit console output');
        $this->assertFileDoesNotExist($this->tmpDir . '/coverage-report.md', 'worker mode must not write output_file');
        $this->assertFileDoesNotExist(
            $this->tmpDir . '/coverage.junit.xml',
            'worker mode must not write junit_output (merge CLI is the canonical paratest renderer)',
        );
        $this->assertFileDoesNotExist(
            $this->tmpDir . '/coverage.json',
            'worker mode must not write json_output (merge CLI is the canonical paratest renderer)',
        );
        $this->assertFileDoesNotExist(
            $this->tmpDir . '/coverage.html',
            'worker mode must not write html_output (merge CLI is the canonical paratest renderer)',
        );

        $loaded = CoverageSidecarReader::readDir($this->tmpDir);
        $this->assertCount(1, $loaded);
        // Current envelope: coverage, strict trackers, SDK exercise, and the
        // deprecation counts are nested; no baseline outside a generation run.
        $this->assertSame(CoverageSidecarEnvelope::ENVELOPE_VERSION, $loaded[0]['envelopeVersion']);
        $this->assertArrayNotHasKey('baseline', $loaded[0]);
        $this->assertSame(1, $loaded[0]['coverage']['version']);
        $this->assertArrayHasKey('petstore-3.0', $loaded[0]['coverage']['specs']);
        $this->assertSame(
            1,
            $loaded[0]['sdkExercise']['observations']['petstore-3.0']['GET /v1/pets'][200]['application/json'],
        );
        // Issue #499: staged even when empty. A missing half and "this worker
        // used none" must stay distinguishable in the merged report.
        $this->assertSame(
            ['version' => 1, 'deprecations' => []],
            $loaded[0]['deprecations'],
        );
    }

    #[Test]
    public function worker_mode_stages_its_deprecation_counts_in_the_sidecar(): void
    {
        // A worker returns before the end-of-run report, so the sidecar is the
        // only path by which its counts can reach `gesso coverage:merge`.
        set_error_handler(static fn(int $errno): bool => $errno === E_USER_DEPRECATED);

        try {
            for ($i = 0; $i < 2; $i++) {
                Deprecations::notice(
                    id: 'laravel.config.auto_inject_dummy_bearer',
                    subject: "The Laravel config key 'auto_inject_dummy_bearer'",
                    replacement: "'auto_inject_dummy_credentials'",
                    removedIn: '3.0',
                );
            }
        } finally {
            restore_error_handler();
        }

        putenv('TEST_TOKEN=3');
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $loaded = CoverageSidecarReader::readDir($this->tmpDir);
        $this->assertCount(1, $loaded);
        $this->assertSame(
            [
                'version' => 1,
                'deprecations' => [
                    'laravel.config.auto_inject_dummy_bearer' => ['count' => 2, 'removed_in' => '3.0'],
                ],
            ],
            $loaded[0]['deprecations'],
        );
    }

    #[Test]
    public function injected_trackers_drive_worker_sidecar_payload(): void
    {
        // Issue #229: when production code (the extension) injects tracker
        // instances into the subscriber, the worker-mode sidecar must
        // serialize THOSE instances — not whatever the process-global
        // ::current() locator happens to point at. A regression that drops
        // the field assignment would silently serialize the wrong state and
        // the merge CLI would aggregate empty payloads.
        $coverageTracker = new OpenApiCoverageTracker();
        $coverageTracker->recordResponseOn(
            'petstore-3.0',
            'POST',
            '/v1/pets',
            '201',
            'application/json',
            schemaValidated: true,
        );
        $strictRequiredTracker = new StrictRequiredTracker();
        $strictRequiredTracker->recordOn(
            'petstore-3.0',
            'POST',
            '/v1/pets',
            '201',
            'application/json',
            ['/' => ['id', 'name']],
        );
        $sdkExerciseTracker = new SdkExerciseCoverageTracker();
        $sdkExerciseTracker->recordOn(
            'petstore-3.0',
            'POST',
            '/v1/pets',
            '201',
            'application/json',
        );

        // Process-global locator points at fresh, EMPTY trackers — if the
        // subscriber ever read from current() instead of the injected refs,
        // the sidecar would serialize this empty state.
        OpenApiCoverageTracker::resetCurrent();
        StrictRequiredTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiCoverageTracker::setCurrent(new OpenApiCoverageTracker());
        StrictRequiredTracker::setCurrent(new StrictRequiredTracker());
        SdkExerciseCoverageTracker::setCurrent(new SdkExerciseCoverageTracker());

        putenv('TEST_TOKEN=9');

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            coverageTracker: $coverageTracker,
            strictRequiredTracker: $strictRequiredTracker,
            sdkExerciseCoverageTracker: $sdkExerciseTracker,
            sidecarDir: $this->tmpDir,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $loaded = CoverageSidecarReader::readDir($this->tmpDir);
        $this->assertCount(1, $loaded);
        // Sidecar must contain the INJECTED coverage tracker's POST recording.
        $this->assertArrayHasKey(
            'POST /v1/pets',
            $loaded[0]['coverage']['specs']['petstore-3.0'],
            'sidecar must serialize the injected coverage tracker, not ::current()',
        );
        // And the injected strict_required tracker's observation.
        $this->assertArrayHasKey(
            'POST /v1/pets',
            $loaded[0]['strictRequired']['observations']['petstore-3.0'],
            'sidecar must serialize the injected strict_required tracker, not ::current()',
        );
        $this->assertArrayHasKey(
            'POST /v1/pets',
            $loaded[0]['sdkExercise']['observations']['petstore-3.0'],
            'sidecar must serialize the injected SDK exercise tracker, not ::current()',
        );
    }

    #[Test]
    public function a_worker_that_did_not_record_leaves_the_strict_halves_out_and_still_merges(): void
    {
        // Issue #725: an empty half would read as "recorded, saw nothing",
        // so the merge could not tell which workers a strict gate covers.
        $coverageTracker = new OpenApiCoverageTracker();
        $coverageTracker->recordResponseOn('petstore-3.0', 'POST', '/v1/pets', '201', 'application/json', schemaValidated: true);
        $strictRequiredTracker = new StrictRequiredTracker();
        $strictRequiredTracker->setRecording(false);
        $strictAdditionalPropertiesTracker = new StrictAdditionalPropertiesTracker();
        $strictAdditionalPropertiesTracker->setRecording(false);

        putenv('TEST_TOKEN=4');

        (new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            coverageTracker: $coverageTracker,
            strictRequiredTracker: $strictRequiredTracker,
            sidecarDir: $this->tmpDir,
            strictAdditionalPropertiesTracker: $strictAdditionalPropertiesTracker,
        ))->notify($this->fakeExecutionFinished());

        $loaded = CoverageSidecarReader::readDir($this->tmpDir);
        $this->assertCount(1, $loaded);
        $this->assertArrayNotHasKey('strictRequired', $loaded[0]);
        $this->assertArrayNotHasKey('strictAdditionalProperties', $loaded[0]);

        $stdout = '';
        $stderr = '';
        $exit = (new CoverageMergeCommand(
            stdoutWriter: static function (string $message) use (&$stdout): void {
                $stdout .= $message;
            },
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        ))->run([
            'sidecar_dir' => $this->tmpDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => ['petstore-3.0'],
            'cleanup' => true,
        ]);

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('POST /v1/pets', $stdout);
        $this->assertStringNotContainsString('Strict', $stderr);
    }

    #[Test]
    public function worker_mode_writes_empty_sidecar_when_no_coverage_recorded(): void
    {
        // Pinning that workers always emit a sidecar — even an empty one —
        // so the merge CLI never silently misses a worker that happened to
        // run no contract assertions. Skipping the write here would make
        // "0 tests touched the spec" indistinguishable from "the worker
        // crashed before writing".
        putenv('TEST_TOKEN=2');

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
        );

        $subscriber->notify($this->fakeExecutionFinished());

        $loaded = CoverageSidecarReader::readDir($this->tmpDir);
        $this->assertCount(1, $loaded);
        $this->assertSame([], $loaded[0]['coverage']['specs']);
    }

    #[Test]
    public function an_explicit_sidecar_token_exports_state_without_paratest(): void
    {
        // Issue #434: sharding a suite across CI *jobs* puts each runner in
        // the same "one slice per process" position as a paratest worker,
        // but nothing in the environment says so. Naming the shard is the
        // opt-in, and the name is what keeps the uploaded artifacts apart.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        putenv('GESSO_SIDECAR_TOKEN=Feature');

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: $this->tmpDir . '/coverage-report.md',
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $stdout = (string) ob_get_clean();

        $this->assertSame('', $stdout, 'an exporting shard must not emit console output');
        $this->assertFileDoesNotExist($this->tmpDir . '/coverage-report.md');
        $this->assertFileExists(
            $this->tmpDir . '/part-Feature-' . (string) getmypid() . '.json',
            'the shard name must reach the filename so artifacts from other shards cannot collide',
        );

        $loaded = CoverageSidecarReader::readDir($this->tmpDir);
        $this->assertCount(1, $loaded);
        $this->assertArrayHasKey('petstore-3.0', $loaded[0]['coverage']['specs']);
    }

    #[Test]
    public function an_explicit_sidecar_token_wins_over_the_paratest_token(): void
    {
        // A sharded job may also run paratest inside it. The shard name has
        // to namespace the sidecars — paratest's 1..N slot index repeats in
        // every job, so `part-1-<pid>.json` from two runners can collide once
        // the artifacts are downloaded into one directory. The pid keeps the
        // workers within a shard apart.
        putenv('TEST_TOKEN=1');
        putenv('GESSO_SIDECAR_TOKEN=E2E');

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
        );

        $subscriber->notify($this->fakeExecutionFinished());

        $this->assertFileExists($this->tmpDir . '/part-E2E-' . (string) getmypid() . '.json');
        $this->assertFileDoesNotExist($this->tmpDir . '/part-1-' . (string) getmypid() . '.json');
    }

    #[Test]
    public function a_blank_sidecar_token_leaves_the_run_rendering_in_process(): void
    {
        // `GESSO_SIDECAR_TOKEN=` in a CI matrix that only fills the variable
        // for some jobs must not silently swallow the report of the others.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        putenv('GESSO_SIDECAR_TOKEN= ');
        mkdir($this->tmpDir, 0o755, recursive: true);

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $stdout = (string) ob_get_clean();

        $this->assertNotSame('', $stdout);
        $this->assertSame([], CoverageSidecarReader::readDir($this->tmpDir));
    }

    #[Test]
    public function sequential_mode_renders_as_before_when_test_token_unset(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

        $outputFile = $this->tmpDir . '/coverage-report.md';
        mkdir($this->tmpDir, 0o755, recursive: true);

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: $outputFile,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $stdout = (string) ob_get_clean();

        $this->assertNotSame('', $stdout, 'sequential mode must render to stdout');
        $this->assertFileExists($outputFile, 'sequential mode must write output_file');
        $this->assertSame([], CoverageSidecarReader::readDir($this->tmpDir));
    }

    #[Test]
    public function sequential_mode_writes_junit_output_when_configured(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

        mkdir($this->tmpDir, 0o755, recursive: true);
        $junitPath = $this->tmpDir . '/coverage.junit.xml';

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
            junitOutput: $junitPath,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertFileExists($junitPath, 'sequential mode must write junit_output when configured');
        $contents = (string) file_get_contents($junitPath);
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"', $contents);
        $this->assertStringContainsString('<testsuites', $contents);
        $this->assertStringContainsString('openapi.coverage.petstore-3.0', $contents);
    }

    #[Test]
    public function sequential_mode_writes_json_output_when_configured(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

        mkdir($this->tmpDir, 0o755, recursive: true);
        $jsonPath = $this->tmpDir . '/coverage.json';

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
            jsonOutput: $jsonPath,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertFileExists($jsonPath, 'sequential mode must write json_output when configured');
        $decoded = json_decode((string) file_get_contents($jsonPath), true);
        $this->assertIsArray($decoded);
        $this->assertSame(3, $decoded['schema_version']);
        $this->assertArrayHasKey('petstore-3.0', $decoded['specs']);
    }

    #[Test]
    public function sequential_mode_warns_and_continues_when_junit_write_fails(): void
    {
        // Severity asymmetry from PR #206: a subscriber-side write failure
        // emits a WARN and keeps going (no exit). The merge CLI's contract is
        // FATAL+exit-1 (pinned by CoverageMergeCommandTest). This test pins
        // the subscriber half so the asymmetry can't drift unnoticed.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

        mkdir($this->tmpDir, 0o755, recursive: true);
        // Unwritable target — parent dir exists check passes (we are not
        // exercising the bootstrap-time gate), but the actual write will fail
        // because the path is a directory rather than a regular file.
        $junitPath = $this->tmpDir . '/coverage.junit.xml';
        mkdir($junitPath, 0o755, recursive: true);

        $stderrLog = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderrLog): void {
                $stderrLog .= $msg;
            },
            sidecarDir: $this->tmpDir,
            junitOutput: $junitPath,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        @rmdir($junitPath);

        $this->assertStringContainsString('WARNING', $stderrLog);
        $this->assertStringContainsString('JUnit XML', $stderrLog);
    }

    #[Test]
    public function sequential_mode_writes_html_output_when_configured(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

        mkdir($this->tmpDir, 0o755, recursive: true);
        $htmlPath = $this->tmpDir . '/coverage.html';

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
            htmlOutput: $htmlPath,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertFileExists($htmlPath, 'sequential mode must write html_output when configured');
        $contents = (string) file_get_contents($htmlPath);
        $this->assertStringStartsWith('<!DOCTYPE html>', $contents);
        $this->assertStringContainsString('petstore-3.0', $contents);
    }

    #[Test]
    public function sequential_mode_warns_and_continues_when_html_write_fails(): void
    {
        // Parity with the JUnit and JSON WARN tests — the HTML dispatch path
        // must obey the same WARN-and-continue contract.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

        mkdir($this->tmpDir, 0o755, recursive: true);
        $htmlPath = $this->tmpDir . '/coverage.html';
        mkdir($htmlPath, 0o755, recursive: true);

        $stderrLog = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderrLog): void {
                $stderrLog .= $msg;
            },
            sidecarDir: $this->tmpDir,
            htmlOutput: $htmlPath,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        @rmdir($htmlPath);

        $this->assertStringContainsString('WARNING', $stderrLog);
        $this->assertStringContainsString('HTML', $stderrLog);
    }

    #[Test]
    public function sequential_mode_warns_and_continues_when_json_write_fails(): void
    {
        // Parity with sequential_mode_warns_and_continues_when_junit_write_fails
        // — the JSON dispatch path must obey the same WARN-and-continue
        // contract so the asymmetry is consistent across all formats.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

        mkdir($this->tmpDir, 0o755, recursive: true);
        $jsonPath = $this->tmpDir . '/coverage.json';
        mkdir($jsonPath, 0o755, recursive: true);

        $stderrLog = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderrLog): void {
                $stderrLog .= $msg;
            },
            sidecarDir: $this->tmpDir,
            jsonOutput: $jsonPath,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        @rmdir($jsonPath);

        $this->assertStringContainsString('WARNING', $stderrLog);
        $this->assertStringContainsString('JSON', $stderrLog);
    }

    #[Test]
    public function worker_mode_keeps_running_when_sidecar_write_fails(): void
    {
        // The contract assertion that triggered notify() must never be
        // demoted to a hard failure by a sidecar I/O error — the user's
        // tests already passed; sidecar trouble is a CI artifact concern.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        putenv('TEST_TOKEN=1');

        // Pass a path that points at an existing FILE, not a directory, so
        // mkdir/rename both fail. The subscriber must catch, warn, and
        // (per C2) drop a failure marker the merge CLI can detect.
        $blocker = sys_get_temp_dir() . '/openapi-coverage-blocker-' . uniqid('', true);
        file_put_contents($blocker, 'not a dir');

        $stderrLog = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $blocker,
            stderrWriter: static function (string $msg) use (&$stderrLog): void {
                $stderrLog .= $msg;
            },
        );

        $exception = null;

        try {
            $subscriber->notify($this->fakeExecutionFinished());
        } catch (Throwable $e) {
            $exception = $e;
        } finally {
            @unlink($blocker);
        }

        $this->assertNull($exception, 'sidecar write failure must NOT bubble out of notify()');
        $this->assertStringContainsString('WARNING', $stderrLog);
        $this->assertStringContainsString('sidecar', $stderrLog);
    }

    #[Test]
    public function an_explicit_run_id_scopes_the_sidecar_filename(): void
    {
        putenv('TEST_TOKEN=1');
        putenv('GESSO_RUN_ID=ci-7');

        $this->workerSubscriber()->notify($this->fakeExecutionFinished());

        $this->assertFileExists($this->tmpDir . '/part-1-' . (string) getmypid() . '.ci-7.json');
    }

    #[Test]
    public function a_paratest_worker_scopes_its_sidecar_to_the_master_pid(): void
    {
        if (!function_exists('posix_getppid')) {
            $this->markTestSkipped('ext-posix is required to derive the paratest run id.');
        }
        putenv('TEST_TOKEN=1');

        $this->workerSubscriber()->notify($this->fakeExecutionFinished());

        $paths = CoverageSidecarReader::listPaths($this->tmpDir);
        $this->assertCount(1, $paths);
        $this->assertSame((string) posix_getppid(), CoverageSidecarReader::runIdOf($paths[0]));
    }

    #[Test]
    public function a_named_shard_without_an_explicit_run_id_stays_unscoped(): void
    {
        // Shards run on separate machines; a per-machine id would split them.
        putenv('TEST_TOKEN=1');
        putenv('GESSO_SIDECAR_TOKEN=Unit');

        $this->workerSubscriber()->notify($this->fakeExecutionFinished());

        $paths = CoverageSidecarReader::listPaths($this->tmpDir);
        $this->assertCount(1, $paths);
        $this->assertNull(CoverageSidecarReader::runIdOf($paths[0]));
    }

    #[Test]
    public function worker_mode_writes_failure_marker_when_sidecar_write_fails(): void
    {
        // C2: when the sidecar write fails, the worker drops a
        // `failed-<token>.json` marker in the sidecar dir so the merge CLI
        // can detect a missing worker and exit non-zero. Without the
        // marker, the merge would silently under-count coverage.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        putenv('TEST_TOKEN=7');
        putenv('GESSO_RUN_ID=r1');

        // sidecarDir is writable but the sidecar write itself fails by
        // pointing the writer at a target whose `*.tmp` rename target is
        // a directory rather than a file. We simulate this more simply
        // by pre-occupying the final filename with a directory.
        mkdir($this->tmpDir, 0o755, recursive: true);
        $expectedSidecar = $this->tmpDir . '/part-7-' . (string) getmypid() . '.r1.json';
        mkdir($expectedSidecar, 0o755);

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
            stderrWriter: static fn(string $msg): null => null,
        );

        $subscriber->notify($this->fakeExecutionFinished());

        $markerPath = $this->tmpDir . '/failed-7-' . (string) getmypid() . '.r1.json';
        $this->assertFileExists($markerPath, 'C2: failure marker must be dropped');
        $payload = json_decode((string) file_get_contents($markerPath), true);
        $this->assertSame('7', $payload['testToken']);
        $this->assertNotEmpty($payload['reason']);

        @unlink($markerPath);
        @rmdir($expectedSidecar);
    }

    /** @param list<string> $env */
    #[Test]
    #[DataProvider('provideAn_enforcing_worker_stages_its_hits_with_its_partial_reasonCases')]
    public function an_enforcing_worker_stages_its_hits_with_its_partial_reason(array $env, string $partial, ?string $expected, ?string $shard): void
    {
        // Issue #740: the merge evaluates staleness on the union of hits.
        $hit = new ViolationFingerprint('petstore-3.0', 'GET', '/v1/pets', '200', 'application/json', 'response.body', '/a', 'type');
        $baseline = new ViolationBaseline();
        $baseline->add($hit);
        $baseline->add(new ViolationFingerprint('petstore-3.0', 'GET', '/v1/pets', '200', 'application/json', 'response.body', '/b', 'type'));
        $enforcer = new ViolationBaselineEnforcer($baseline);
        $enforcer->markHits((static function () use ($hit): ViolationBaseline {
            $hits = new ViolationBaseline();
            $hits->add($hit);

            return $hits;
        })());
        ViolationBaselineEnforcer::setCurrent($enforcer);
        foreach ($env as $assignment) {
            putenv($assignment);
        }
        $tracer = new TestRunCompletionTracer();
        $tracer->trace(self::executionStarted(1));
        $tracer->trace((new ReflectionClass(Finished::class))->newInstanceWithoutConstructor());

        try {
            $this->workerSubscriber(
                baselineCompletionTracer: $tracer,
                partialRun: PartialRunDecision::partial($partial),
                namedShardPartialRun: $partial === '--testsuite' ? null : PartialRunDecision::partial('--filter'),
            )->notify($this->fakeExecutionFinished());
        } finally {
            ViolationBaselineEnforcer::resetCurrent();
        }

        $half = CoverageSidecarReader::readDir($this->tmpDir)[0]['baselineHits'];
        $this->assertSame($expected, $half['partialRun']);
        $this->assertNull($half['incomplete']);
        $this->assertSame($shard, $half['shard']);
        $this->assertSame(ViolationBaselineFile::toDocument($baseline), $half['enforced']);
        $state = ViolationBaselineEnforcer::parseState($half);
        $this->assertSame(1, $state['hits']->count());
        $this->assertTrue($state['hits']->contains($hit));
    }

    #[Test]
    public function an_enforcing_worker_that_cannot_prove_a_clean_run_says_so(): void
    {
        ViolationBaselineEnforcer::setCurrent(new ViolationBaselineEnforcer(new ViolationBaseline()));
        putenv('TEST_TOKEN=1');

        try {
            $this->workerSubscriber(baselineCompletionTracer: new TestRunCompletionTracer())->notify($this->fakeExecutionFinished());
            putenv('TEST_TOKEN=2');
            $this->workerSubscriber()->notify($this->fakeExecutionFinished());
        } finally {
            ViolationBaselineEnforcer::resetCurrent();
        }

        $incomplete = array_map(
            static fn(array $sidecar): mixed => $sidecar['baselineHits']['incomplete'],
            CoverageSidecarReader::readDir($this->tmpDir),
        );
        sort($incomplete);
        $this->assertSame(['completion unknown', 'test plan unknown'], $incomplete);
    }

    #[Test]
    public function a_worker_that_ran_no_tests_is_not_evidence(): void
    {
        // An unknown --testsuite plans zero tests: nothing failed, nothing ran.
        ViolationBaselineEnforcer::setCurrent(new ViolationBaselineEnforcer(new ViolationBaseline()));
        putenv('GESSO_SIDECAR_TOKEN=a');
        $tracer = new TestRunCompletionTracer();
        $tracer->trace(self::executionStarted(0));

        try {
            $this->workerSubscriber(baselineCompletionTracer: $tracer)->notify($this->fakeExecutionFinished());
        } finally {
            ViolationBaselineEnforcer::resetCurrent();
        }

        $this->assertSame('no tests ran', CoverageSidecarReader::readDir($this->tmpDir)[0]['baselineHits']['incomplete']);
    }

    #[Test]
    public function a_worker_without_an_enforcer_stages_no_hits(): void
    {
        putenv('TEST_TOKEN=1');
        $this->workerSubscriber()->notify($this->fakeExecutionFinished());

        $this->assertArrayNotHasKey('baselineHits', CoverageSidecarReader::readDir($this->tmpDir)[0]);
    }

    private static function executionStarted(int $plannedTests): ExecutionStarted
    {
        $suite = (new ReflectionClass(TestSuiteWithName::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(TestSuite::class, 'count'))->setValue($suite, $plannedTests);
        $event = (new ReflectionClass(ExecutionStarted::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ExecutionStarted::class, 'testSuite'))->setValue($event, $suite);

        return $event;
    }

    private function workerSubscriber(
        ?TestRunCompletionTracer $baselineCompletionTracer = null,
        ?PartialRunDecision $partialRun = null,
        ?PartialRunDecision $namedShardPartialRun = null,
    ): CoverageReportSubscriber {
        return new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sidecarDir: $this->tmpDir,
            partialRun: $partialRun,
            baselineCompletionTracer: $baselineCompletionTracer,
            namedShardPartialRun: $namedShardPartialRun,
        );
    }

    /**
     * Build a stub `ExecutionFinished` without invoking its constructor. The
     * subscriber's `notify()` does not read the event, so a structurally
     * valid stand-in is enough — and the real Telemetry constructor signature
     * has churned across PHPUnit 12/13, which would force version-gated
     * stub builders that add no test value.
     */
    private function fakeExecutionFinished(): ExecutionFinished
    {
        return (new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor();
    }
}
