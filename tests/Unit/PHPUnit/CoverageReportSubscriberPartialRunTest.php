<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\PartialRunDecision;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function is_dir;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function putenv;
use function rmdir;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Pins the issue #221 contract on {@see CoverageReportSubscriber}: when
 * a non-null {@see PartialRunDecision} is supplied, the subscriber must
 * skip every persistent file write (output_file, junit_output,
 * json_output, html_output, GITHUB_STEP_SUMMARY) and emit a single
 * stderr WARNING enumerating the skipped targets. Console rendering
 * must remain unaffected; the threshold gate skips with a NOTE
 * (issue #438).
 */
class CoverageReportSubscriberPartialRunTest extends TestCase
{
    private string $tmpDir = '';
    private ?string $previousTestToken = null;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');

        $this->tmpDir = sys_get_temp_dir() . '/openapi-coverage-partial-' . uniqid('', true);
        mkdir($this->tmpDir, 0o755, recursive: true);

        $current = getenv('TEST_TOKEN');
        $this->previousTestToken = $current === false ? null : $current;
        putenv('TEST_TOKEN');
    }

    protected function tearDown(): void
    {
        if ($this->previousTestToken === null) {
            putenv('TEST_TOKEN');
        } else {
            putenv('TEST_TOKEN=' . $this->previousTestToken);
        }

        if (is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $entry) {
                @unlink($entry);
            }
            @rmdir($this->tmpDir);
        }

        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function partial_run_skips_output_file_write_and_emits_warning(): void
    {
        $this->recordOneEndpoint();
        $outputFile = $this->tmpDir . '/coverage.md';

        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: $outputFile,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $this->tmpDir,
            partialRun: $this->partial('--filter'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertFileDoesNotExist($outputFile, 'partial run must not overwrite output_file');
        $this->assertStringContainsString('[OpenAPI Coverage] WARNING', $stderr);
        $this->assertStringContainsString('coverage.report_output.markdown', $stderr);
        $this->assertStringContainsString('--filter', $stderr);
    }

    #[Test]
    public function summary_line_reports_the_threshold_gate_as_skipped_on_a_partial_run(): void
    {
        $this->recordOneEndpoint();

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::SUMMARY,
            githubSummaryPath: null,
            stderrWriter: static fn(string $msg): null => null,
            sidecarDir: $this->tmpDir,
            minResponseCoverage: 100.0,
            partialRun: $this->partial('--filter'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $stdout = (string) ob_get_clean();

        $this->assertMatchesRegularExpression('/\A\n\nGesso coverage: [^\n]*, gate skipped\n\z/', $stdout);
    }

    #[Test]
    public function partial_run_skips_junit_json_html_outputs_in_a_single_warning(): void
    {
        $this->recordOneEndpoint();
        $outputFile = $this->tmpDir . '/coverage.md';
        $junitPath = $this->tmpDir . '/coverage.junit.xml';
        $jsonPath = $this->tmpDir . '/coverage.json';
        $htmlPath = $this->tmpDir . '/coverage.html';

        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: $outputFile,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $this->tmpDir,
            junitOutput: $junitPath,
            jsonOutput: $jsonPath,
            htmlOutput: $htmlPath,
            partialRun: $this->partial('test paths'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertFileDoesNotExist($outputFile);
        $this->assertFileDoesNotExist($junitPath);
        $this->assertFileDoesNotExist($jsonPath);
        $this->assertFileDoesNotExist($htmlPath);

        // One warning enumerating every configured target.
        $this->assertSame(1, substr_count($stderr, '[OpenAPI Coverage] WARNING'), 'one consolidated warning expected');
        $this->assertStringContainsString('coverage.report_output.markdown', $stderr);
        $this->assertStringContainsString('coverage.report_output.junit', $stderr);
        $this->assertStringContainsString('coverage.report_output.json', $stderr);
        $this->assertStringContainsString('coverage.report_output.html', $stderr);
    }

    #[Test]
    public function partial_run_skips_github_step_summary_append(): void
    {
        // GITHUB_STEP_SUMMARY uses FILE_APPEND (no overwrite), but a
        // partial-run coverage block would still mislead in a CI summary.
        // Treat it as a persistent artifact and skip uniformly.
        $this->recordOneEndpoint();
        $summary = $this->tmpDir . '/step-summary.md';
        file_put_contents($summary, "pre-existing\n");

        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: $summary,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $this->tmpDir,
            partialRun: $this->partial('--group'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame("pre-existing\n", file_get_contents($summary), 'GITHUB_STEP_SUMMARY must not be appended to on partial runs');
        $this->assertStringContainsString('GITHUB_STEP_SUMMARY', $stderr);
    }

    #[Test]
    public function partial_run_still_renders_console_output(): void
    {
        $this->recordOneEndpoint();

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: $this->tmpDir . '/coverage.md',
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static fn(string $msg): null => null,
            sidecarDir: $this->tmpDir,
            partialRun: $this->partial('--filter'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $stdout = (string) ob_get_clean();

        $this->assertNotSame('', $stdout, 'partial run still renders the console summary so developers see what was covered');
    }

    #[Test]
    public function partial_run_skips_threshold_gate(): void
    {
        // Issue #438 (reverses the original issue #221 stance): a subset
        // cannot prove a suite-wide coverage rate, so the gate skips on
        // partial runs like strict_required and baseline staleness do,
        // leaving a NOTE in place of the FAIL/exit.
        $this->recordOneEndpoint();

        $exitCode = null;
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $this->tmpDir,
            minEndpointCoverage: 80.0,
            minCoverageStrict: true,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            partialRun: $this->partial('--filter'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode, 'threshold gate must not fire on partial runs');
        $this->assertStringNotContainsString('FAIL:', $stderr);
        $this->assertStringContainsString('[Gesso] NOTE:', $stderr);
        $this->assertStringContainsString('skipped on partial runs', $stderr);
    }

    #[Test]
    public function partial_run_emits_no_warning_when_no_persistent_outputs_configured(): void
    {
        // No false alarm when the user isn't using any persistent output:
        // there is nothing being "skipped", so silence is correct.
        $this->recordOneEndpoint();

        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $this->tmpDir,
            partialRun: $this->partial('--filter'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame('', $stderr, 'no WARNING when there are no persistent outputs to skip');
    }

    #[Test]
    public function partial_run_under_paratest_worker_still_writes_sidecar(): void
    {
        // Worker-mode (`TEST_TOKEN`) short-circuits BEFORE the partial-run
        // skip path, so sidecars must always be written even on `--filter`
        // shards. Inverting this ordering would silently under-count
        // coverage by N workers' worth of data and the merge CLI would
        // have nothing to aggregate. Pin the ordering here so a future
        // refactor that lifts the partial-run check into `notify()` cannot
        // accidentally break paratest.
        $this->recordOneEndpoint();
        putenv('TEST_TOKEN=3');

        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: $this->tmpDir . '/coverage.md',
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $this->tmpDir,
            partialRun: $this->partial('--filter'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $stdout = (string) ob_get_clean();

        $sidecars = glob($this->tmpDir . '/part-3-*.json') ?: [];
        $this->assertCount(1, $sidecars, 'worker mode must write its sidecar even under a partial run');
        $this->assertSame('', $stdout, 'worker mode must not render to stdout');
        $this->assertSame('', $stderr, 'partial-run WARNING must not fire in worker mode (the merge CLI is the gate)');
        $this->assertFileDoesNotExist($this->tmpDir . '/coverage.md', 'worker mode never writes output_file');
    }

    #[Test]
    public function full_run_behavior_unchanged_when_partial_run_null(): void
    {
        // Backwards-compat smoke: omitting the partialRun parameter (or
        // passing null, which is the full-run signal under the new
        // `?PartialRunDecision` API) means pre-#221 behavior — output_file
        // is written, no WARNING.
        $this->recordOneEndpoint();
        $outputFile = $this->tmpDir . '/coverage.md';

        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: $outputFile,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $this->tmpDir,
            partialRun: null,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertFileExists($outputFile);
        $this->assertSame('', $stderr);
    }

    private function recordOneEndpoint(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
    }

    /**
     * Build a {@see PartialRunDecision} carrying the given reason
     * fragment. Tests use this to keep the partial-run payload short and
     * to pin the exact reason that the subscriber's WARNING surfaces.
     */
    private function partial(string $reason): PartialRunDecision
    {
        return PartialRunDecision::partial($reason);
    }

    /**
     * Build a stub `ExecutionFinished` without invoking its constructor —
     * `notify()` doesn't read the event, and PHPUnit's Telemetry ctor
     * has churned across 11/12/13 (matches the pattern already used in
     * the worker-mode / threshold sibling tests).
     */
    private function fakeExecutionFinished(): ExecutionFinished
    {
        return (new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor();
    }
}
