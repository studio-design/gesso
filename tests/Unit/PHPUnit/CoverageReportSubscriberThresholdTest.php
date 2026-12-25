<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use const JSON_THROW_ON_ERROR;

use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Internal\PartialRunDecision;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Helpers\FakeHttpClient;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesMode;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredMode;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function file_get_contents;
use function getenv;
use function glob;
use function is_dir;
use function json_decode;
use function mkdir;
use function ob_end_clean;
use function ob_get_clean;
use function ob_start;
use function putenv;
use function rmdir;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Pins the issue #135 contract on {@see CoverageReportSubscriber}: in
 * sequential mode the threshold gate runs after rendering; in worker mode
 * the gate is skipped entirely (merge CLI is the gating point for paratest).
 */
class CoverageReportSubscriberThresholdTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    private string $tmpDir = '';
    private ?string $previousTestToken = null;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiCoverageTracker::current()->resetOn();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');

        $this->tmpDir = sys_get_temp_dir() . '/openapi-coverage-threshold-' . uniqid('', true);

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
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        Deprecations::resetForTesting();
        parent::tearDown();
    }

    #[Test]
    public function strict_threshold_miss_invokes_exit_handler_with_one(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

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
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame(1, $exitCode, 'strict threshold miss must request exit(1)');
        $this->assertStringContainsString('[OpenAPI Coverage] FAIL:', $stderr);
        $this->assertStringContainsString('endpoint coverage', $stderr);
    }

    #[Test]
    public function a_threshold_miss_exits_when_strict_is_omitted(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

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
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('[OpenAPI Coverage] FAIL:', $stderr);
    }

    #[Test]
    public function non_strict_threshold_miss_only_warns(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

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
            minCoverageStrict: false,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode, 'warn-only mode must not exit');
        $this->assertStringContainsString('[OpenAPI Coverage] WARN:', $stderr);
    }

    #[Test]
    public function worker_mode_does_not_evaluate_threshold(): void
    {
        // In paratest the merge CLI is the gate. Worker subscribers must not
        // double-evaluate — that would short-circuit a worker before its
        // sidecar reaches the merge step.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        putenv('TEST_TOKEN=3');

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
        );

        $subscriber->notify($this->fakeExecutionFinished());

        $this->assertNull($exitCode);
        $this->assertStringNotContainsString('FAIL:', $stderr);
        $this->assertStringNotContainsString('WARN:', $stderr);
    }

    #[Test]
    public function strict_threshold_fails_when_no_coverage_recorded(): void
    {
        // C2: a strict CI gate must not silently pass when zero contract
        // assertions ran. Pre-fix, the subscriber's `if ($results === [])`
        // early-return skipped the gate entirely → exit 0, missed signal.
        // No `recordResponseOn()` call here — `computeAllResults()` returns [].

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
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('FATAL', $stderr);
        $this->assertStringContainsString('no contract test coverage was recorded', $stderr);
    }

    #[Test]
    public function warn_only_threshold_logs_when_no_coverage_recorded(): void
    {
        // Symmetric to the strict case but stays exit 0 — a warn-only CI
        // still surfaces the misconfiguration without breaking the build.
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
            minCoverageStrict: false,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode);
        $this->assertStringContainsString('WARNING', $stderr);
        $this->assertStringContainsString('no contract test coverage was recorded', $stderr);
    }

    #[Test]
    public function no_coverage_without_threshold_stays_silent(): void
    {
        // Backwards compat: when no threshold is configured, an empty run
        // must not start emitting noise — that would break callers who
        // don't use the gate.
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
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode);
        $this->assertSame('', $stderr);
    }

    #[Test]
    public function strict_threshold_miss_on_response_only_invokes_exit_handler(): void
    {
        // Symmetric coverage: the endpoint-only path is exercised above; pin
        // the response-only path so a future refactor that swaps
        // minEndpoint/minResponse parameters would surface here.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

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
            minEndpointCoverage: null,
            minResponseCoverage: 80.0,
            minCoverageStrict: true,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('response coverage', $stderr);
        $this->assertStringNotContainsString('endpoint coverage', $stderr);
    }

    #[Test]
    public function passing_threshold_does_not_emit_anything(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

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
            minEndpointCoverage: 0.0, // anything >= 0 passes
            minCoverageStrict: true,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode);
        $this->assertStringNotContainsString('FAIL:', $stderr);
        $this->assertStringNotContainsString('WARN:', $stderr);
    }

    #[Test]
    public function sdk_only_activity_renders_and_strict_threshold_miss_exits(): void
    {
        $tracker = new SdkExerciseCoverageTracker();
        $tracker->recordOn('sdk-exercise-coverage', 'GET', '/pets', '200', 'application/json');

        $exitCode = null;
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['sdk-exercise-coverage'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            minSdkExerciseCoverage: 100.0,
            minCoverageStrict: true,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            sdkExerciseCoverageTracker: $tracker,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('[sdk-exercise-coverage] SDK responses: 1/5 exercised (20%)', $output);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('SDK exercise coverage 20% < threshold 100%', $stderr);
    }

    #[Test]
    public function sdk_threshold_miss_warns_without_exiting(): void
    {
        $exitCode = null;
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['sdk-exercise-coverage'],
            outputFile: null,
            consoleOutput: ConsoleOutput::ALL,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            minSdkExerciseCoverage: 1.0,
            minCoverageStrict: false,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            sdkExerciseCoverageTracker: new SdkExerciseCoverageTracker(),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('5 unexercised', $output);
        $this->assertStringContainsString('GET /pets  200  application/json  unexercised', $output);
        $this->assertNull($exitCode);
        $this->assertStringContainsString('[OpenAPI Coverage] WARN:', $stderr);
    }

    #[Test]
    public function sdk_exercise_is_hidden_from_human_reports_when_the_suite_never_used_the_harness(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn(
            'sdk-exercise-coverage',
            'GET',
            '/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );
        mkdir($this->tmpDir);
        $paths = [
            'markdown' => $this->tmpDir . '/coverage.md',
            'junit' => $this->tmpDir . '/coverage.xml',
            'json' => $this->tmpDir . '/coverage.json',
            'html' => $this->tmpDir . '/coverage.html',
            'summary' => $this->tmpDir . '/summary.md',
        ];
        $subscriber = new CoverageReportSubscriber(
            specs: ['sdk-exercise-coverage'],
            outputFile: $paths['markdown'],
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: $paths['summary'],
            junitOutput: $paths['junit'],
            jsonOutput: $paths['json'],
            htmlOutput: $paths['html'],
            sdkExerciseCoverageTracker: new SdkExerciseCoverageTracker(),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('[sdk-exercise-coverage] endpoints:', $output);
        $this->assertStringNotContainsString('SDK', $output);
        foreach (['markdown', 'html', 'summary'] as $format) {
            $this->assertStringNotContainsString('SDK', (string) file_get_contents($paths[$format]), $format);
        }
        $this->assertStringNotContainsString('UnexercisedSdkResponseSchema', (string) file_get_contents($paths['junit']));

        // The JSON document stays the full record.
        /** @var array{aggregate: array{sdk_exercise: array{response_total: int}}} $json */
        $json = json_decode((string) file_get_contents($paths['json']), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(5, $json['aggregate']['sdk_exercise']['response_total']);
    }

    #[Test]
    public function sdk_reporting_survives_loader_reset_after_subscriber_construction(): void
    {
        $subscriber = new CoverageReportSubscriber(
            specs: ['sdk-exercise-coverage'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            sdkExerciseCoverageTracker: new SdkExerciseCoverageTracker(),
        );

        // Framework base tests may reset static loader state in tearDown()
        // before PHPUnit dispatches ExecutionFinished.
        OpenApiSpecLoader::reset();

        ob_start();

        try {
            $subscriber->notify($this->fakeExecutionFinished());
        } catch (InvalidOpenApiSpecException $e) {
            $this->fail('ExecutionFinished must retain the boot-time spec configuration: ' . $e->getMessage());
        } finally {
            $output = (string) ob_get_clean();
        }

        $this->assertStringContainsString(
            '[sdk-exercise-coverage] SDK responses: 0/5 exercised (0%), 5 unexercised',
            $output,
        );
    }

    #[Test]
    public function loader_reset_restores_the_remote_reference_policy_too(): void
    {
        $client = new FakeHttpClient();
        OpenApiSpecLoader::configure(
            __DIR__ . '/../../fixtures/specs',
            httpClient: $client,
            requestFactory: new HttpFactory(),
            allowRemoteRefs: true,
            allowedRemoteRefHosts: ['example.com'],
        );
        $subscriber = new CoverageReportSubscriber(
            specs: [],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
        );
        OpenApiSpecLoader::reset();

        ob_start();

        try {
            $subscriber->notify($this->fakeExecutionFinished());
        } finally {
            ob_end_clean();
        }

        $restored = OpenApiSpecLoader::exportConfiguration();
        $this->assertNotNull($restored);
        $this->assertTrue($restored['allowRemoteRefs']);
        $this->assertSame($client, $restored['httpClient']);
        $this->assertSame(['example.com'], $restored['allowedRemoteRefHosts']);
    }

    #[Test]
    public function warn_only_sdk_gate_is_still_evaluated_when_http_evidence_is_empty(): void
    {
        $tracker = new SdkExerciseCoverageTracker();
        $tracker->recordOn('sdk-exercise-coverage', 'GET', '/pets', '200', 'application/json');
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['sdk-exercise-coverage'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
            minEndpointCoverage: 1.0,
            minSdkExerciseCoverage: 100.0,
            minCoverageStrict: false,
            sdkExerciseCoverageTracker: $tracker,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertStringContainsString('configured threshold cannot be evaluated', $stderr);
        $this->assertStringContainsString('SDK exercise coverage 20% < threshold 100%', $stderr);
    }

    #[Test]
    public function persistent_json_output_receives_sdk_results_without_http_results(): void
    {
        $tracker = new SdkExerciseCoverageTracker();
        $tracker->recordOn('sdk-exercise-coverage', 'GET', '/pets', '200', 'application/json');
        mkdir($this->tmpDir, 0o777, true);
        $path = $this->tmpDir . '/coverage.json';

        $subscriber = new CoverageReportSubscriber(
            specs: ['sdk-exercise-coverage'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            jsonOutput: $path,
            sdkExerciseCoverageTracker: $tracker,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        /** @var array<string, mixed> $payload */
        $payload = self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($path));
        $this->assertSame(5, $payload['aggregate']['sdk_exercise']['response_total']);
        $this->assertSame(1, $payload['aggregate']['sdk_exercise']['response_exercised']);
    }

    /** Issue #783: a strict check with no observations did not evaluate the run, so its key stays out. */
    #[Test]
    public function json_output_leaves_out_strict_findings_when_nothing_was_observed(): void
    {
        $coverage = new OpenApiCoverageTracker();
        $coverage->recordResponseOn('petstore-3.0', 'GET', '/v1/pets', '200', 'application/json', schemaValidated: true);
        mkdir($this->tmpDir, 0o777, true);
        $path = $this->tmpDir . '/coverage.json';

        $subscriber = new CoverageReportSubscriber(
            specs: ['petstore-3.0'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            coverageTracker: $coverage,
            strictRequiredTracker: new StrictRequiredTracker(),
            stderrWriter: static function (string $msg): void {},
            jsonOutput: $path,
            strictRequiredMode: StrictRequiredMode::Warn,
            strictAdditionalPropertiesTracker: new StrictAdditionalPropertiesTracker(),
            strictAdditionalPropertiesMode: StrictAdditionalPropertiesMode::Warn,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        /** @var array{specs: array<string, array<string, mixed>>} $payload */
        $payload = self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($path));
        $this->assertArrayNotHasKey('strict_required', $payload['specs']['petstore-3.0']);
        $this->assertArrayNotHasKey('strict_additional_properties', $payload['specs']['petstore-3.0']);
    }

    #[Test]
    public function partial_run_skips_sdk_threshold_with_the_existing_note(): void
    {
        $exitCode = null;
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['sdk-exercise-coverage'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            minSdkExerciseCoverage: 100.0,
            minCoverageStrict: true,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            partialRun: PartialRunDecision::partial('--filter'),
            sdkExerciseCoverageTracker: new SdkExerciseCoverageTracker(),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertStringContainsString('[Gesso] NOTE:', $stderr);
        $this->assertSame(1, substr_count($stderr, 'coverage threshold gate is skipped'));
        $this->assertNull($exitCode);
    }

    #[Test]
    public function partial_run_skips_strict_threshold_gate_with_note(): void
    {
        // Issue #438: a subset run cannot prove a suite-wide coverage rate
        // any more than it can prove a strict_required intersection. The
        // gate must skip (with a NOTE naming the selection signal) instead
        // of failing a correct-but-partial run.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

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
            partialRun: PartialRunDecision::partial('--testsuite'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode, 'partial run must not trip the strict threshold gate');
        $this->assertStringNotContainsString('FAIL:', $stderr);
        $this->assertStringContainsString('[Gesso] NOTE:', $stderr);
        $this->assertStringContainsString('skipped on partial runs', $stderr);
        $this->assertStringContainsString('--testsuite', $stderr);
    }

    #[Test]
    public function partial_run_with_no_coverage_skips_strict_gate_with_note(): void
    {
        // Issue #438 reproduction: `--testsuite=Unit` records zero contract
        // coverage — correctly — and the empty-results strict gate exited 1.
        // No recordResponseOn() call here so computeAllResults() returns [].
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
            partialRun: PartialRunDecision::partial('--testsuite'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode, 'a partial run with no coverage must not exit non-zero');
        $this->assertStringNotContainsString('FATAL', $stderr);
        $this->assertStringContainsString('[Gesso] NOTE:', $stderr);
        $this->assertStringContainsString('skipped on partial runs', $stderr);
    }

    #[Test]
    public function partial_run_skips_warn_only_threshold_gate_with_note(): void
    {
        // The warn-only gate skips too: a subset rate compared against a
        // whole-suite threshold is noise, not signal. The NOTE replaces it.
        OpenApiCoverageTracker::current()->recordResponseOn(
            'petstore-3.0',
            'GET',
            '/v1/pets',
            '200',
            'application/json',
            schemaValidated: true,
        );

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
            minCoverageStrict: false,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            partialRun: PartialRunDecision::partial('--filter'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode);
        $this->assertStringNotContainsString('WARN:', $stderr);
        $this->assertStringContainsString('[Gesso] NOTE:', $stderr);
        $this->assertStringContainsString('skipped on partial runs', $stderr);
        $this->assertStringContainsString('--filter', $stderr);
    }

    #[Test]
    public function partial_run_without_threshold_emits_no_gate_note(): void
    {
        // No threshold configured → the skip NOTE would be noise about a
        // gate the user never opted into.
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
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            partialRun: PartialRunDecision::partial('--testsuite'),
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        $this->assertNull($exitCode);
        $this->assertSame('', $stderr);
    }

    /**
     * Issue #856: a validated response whose schema constrains nothing fails
     * the `constrained_response` member.
     */
    #[Test]
    public function strict_constrained_response_miss_exits_with_gso410(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn('unconstrained-responses', 'GET', '/empty', '200', 'application/json', schemaValidated: true);
        OpenApiCoverageTracker::current()->recordResponseOn('unconstrained-responses', 'GET', '/typed', '200', 'application/json', schemaValidated: true);

        [$exitCode, $stderr] = $this->runConstrainedResponseGate(strict: true);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString("[OpenAPI Coverage] FAIL: [GSO410] constrained response coverage 50% < threshold 100%.\n", $stderr);
    }

    #[Test]
    public function warn_only_constrained_response_miss_does_not_exit(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn('unconstrained-responses', 'GET', '/empty', '200', 'application/json', schemaValidated: true);

        [$exitCode, $stderr] = $this->runConstrainedResponseGate(strict: false);

        $this->assertNull($exitCode);
        $this->assertStringContainsString('[OpenAPI Coverage] WARN: [GSO410] constrained response coverage 0% < threshold 100%.', $stderr);
    }

    #[Test]
    public function constrained_response_gate_passes_when_every_validated_row_is_constrained(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn('unconstrained-responses', 'GET', '/typed', '200', 'application/json', schemaValidated: true);

        [$exitCode, $stderr] = $this->runConstrainedResponseGate(strict: true);

        $this->assertNull($exitCode);
        $this->assertStringNotContainsString('GSO410', $stderr);
    }

    #[Test]
    public function partial_run_skips_the_constrained_response_gate_with_the_note(): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn('unconstrained-responses', 'GET', '/empty', '200', 'application/json', schemaValidated: true);

        [$exitCode, $stderr] = $this->runConstrainedResponseGate(strict: true, partialRun: PartialRunDecision::partial('--filter'));

        $this->assertNull($exitCode);
        $this->assertStringNotContainsString('GSO410', $stderr);
        $this->assertSame(1, substr_count($stderr, 'coverage threshold gate is skipped'));
    }

    #[Test]
    public function strict_constrained_response_gate_fails_when_no_coverage_was_recorded(): void
    {
        [$exitCode, $stderr] = $this->runConstrainedResponseGate(strict: true);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('FATAL: [GSO406] no contract test coverage was recorded', $stderr);
    }

    /**
     * @return array{?int, string}
     */
    private function runConstrainedResponseGate(bool $strict, ?PartialRunDecision $partialRun = null): array
    {
        $exitCode = null;
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: ['unconstrained-responses'],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            sidecarDir: $this->tmpDir,
            minCoverageStrict: $strict,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            partialRun: $partialRun,
            minConstrainedResponseCoverage: 100.0,
        );

        ob_start();
        $subscriber->notify($this->fakeExecutionFinished());
        ob_get_clean();

        return [$exitCode, $stderr];
    }

    private function fakeExecutionFinished(): ExecutionFinished
    {
        return (new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor();
    }
}
