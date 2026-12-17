<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Baseline\CoverageBaseline;
use Studio\Gesso\Baseline\CoverageBaselineEntry;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesMode;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredMode;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function copy;
use function file_get_contents;
use function getenv;
use function glob;
use function is_dir;
use function json_decode;
use function mkdir;
use function ob_end_clean;
use function ob_start;
use function putenv;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Issue #940: a spec file named `0.json` has the spec name "0", which PHP
 * stores as the integer key 0 in every spec-keyed array. Each end-of-run
 * output the PHPUnit extension produces must still treat it as a string.
 */
final class CoverageReportSubscriberNumericSpecNameTest extends TestCase
{
    private const SPEC = '0';
    private string $tmpDir = '';
    private ?string $previousTestToken = null;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiCoverageTracker::current()->resetOn();
        StrictRequiredTracker::current()->resetOn();
        OpenApiSpecLoader::reset();

        $this->tmpDir = sys_get_temp_dir() . '/gesso-numeric-spec-' . uniqid('', true);
        mkdir($this->tmpDir, 0o755, recursive: true);
        copy(__DIR__ . '/../../fixtures/specs/under-described.json', $this->tmpDir . '/' . self::SPEC . '.json');
        OpenApiSpecLoader::configure($this->tmpDir);

        $current = getenv('TEST_TOKEN');
        $this->previousTestToken = $current === false ? null : $current;
        putenv('TEST_TOKEN');

        OpenApiCoverageTracker::current()->recordResponseOn(self::SPEC, 'PUT', '/signed-url', '200', 'application/json', schemaValidated: true);
    }

    protected function tearDown(): void
    {
        if ($this->previousTestToken === null) {
            putenv('TEST_TOKEN');
        } else {
            putenv('TEST_TOKEN=' . $this->previousTestToken);
        }
        foreach (glob($this->tmpDir . '/*') ?: [] as $entry) {
            @unlink($entry);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
        StrictRequiredTracker::current()->resetOn();
        OpenApiCoverageTracker::current()->resetOn();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{StrictRequiredMode, null|int, string}> */
    public static function provideThe_strict_required_gate_reports_the_specCases(): iterable
    {
        yield 'warn' => [StrictRequiredMode::Warn, null, 'WARNING'];
        yield 'fail' => [StrictRequiredMode::Fail, 1, 'FATAL'];
    }

    /** @return iterable<string, array{StrictAdditionalPropertiesMode, null|int, string}> */
    public static function provideThe_strict_additional_properties_gate_reports_the_specCases(): iterable
    {
        yield 'warn' => [StrictAdditionalPropertiesMode::Warn, null, 'WARNING'];
        yield 'fail' => [StrictAdditionalPropertiesMode::Fail, 1, 'FATAL'];
    }

    #[Test]
    public function the_html_report_renders_the_spec(): void
    {
        $path = $this->tmpDir . '/coverage.html';
        $stderr = '';
        $this->notify($this->subscriber(htmlOutput: $path, stderr: $stderr));

        $this->assertSame('', $stderr);
        $this->assertStringContainsString('<h2>0</h2>', (string) file_get_contents($path));
    }

    #[Test]
    public function the_junit_report_renders_the_spec(): void
    {
        $path = $this->tmpDir . '/coverage.xml';
        $stderr = '';
        $this->notify($this->subscriber(junitOutput: $path, stderr: $stderr));

        $this->assertSame('', $stderr);
        $this->assertStringContainsString('classname="openapi.coverage.0"', (string) file_get_contents($path));
    }

    #[Test]
    public function the_json_report_keeps_the_spec_as_an_object_key(): void
    {
        $path = $this->tmpDir . '/coverage.json';
        $stderr = '';
        $this->notify($this->subscriber(jsonOutput: $path, stderr: $stderr));

        $this->assertSame('', $stderr);
        $decoded = json_decode((string) file_get_contents($path), false);
        $this->assertObjectHasProperty(self::SPEC, $decoded->specs);
    }

    #[Test]
    public function a_coverage_baseline_generation_writes_the_spec_as_a_string(): void
    {
        $path = $this->tmpDir . '/gesso-coverage-baseline.json';
        $this->notify($this->subscriber(coverageBaselineGeneratePath: $path));

        $this->assertStringContainsString('"spec": "0"', (string) file_get_contents($path));
    }

    #[Test]
    public function a_coverage_baseline_comparison_names_the_spec_in_its_regressions(): void
    {
        $baseline = new CoverageBaseline();
        $baseline->add(CoverageBaselineEntry::create(self::SPEC, 'GET', '/projects/{id}', '200', 'application/json'));

        $stderr = '';
        $exitCode = null;
        $this->notify($this->subscriber(coverageBaseline: $baseline, stderr: $stderr, exitCode: $exitCode));

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('[0] GET /orders/{id} status=200', $stderr);
        $this->assertStringNotContainsString('[0] GET /projects/{id}', $stderr);
    }

    #[Test]
    #[DataProvider('provideThe_strict_required_gate_reports_the_specCases')]
    public function the_strict_required_gate_reports_the_spec(StrictRequiredMode $mode, ?int $expectedExit, string $severity): void
    {
        StrictRequiredTracker::current()->recordOn(self::SPEC, 'PUT', '/signed-url', '200', 'application/json', ['/' => ['expires', 'signed_url', 'url']]);

        $stderr = '';
        $exitCode = null;
        $this->notify($this->subscriber(strictRequiredMode: $mode, stderr: $stderr, exitCode: $exitCode));

        $this->assertSame($expectedExit, $exitCode);
        $this->assertStringContainsString('[OpenAPI Strict Required] ' . $severity, $stderr);
        $this->assertStringContainsString('PUT /signed-url', $stderr);
    }

    #[Test]
    #[DataProvider('provideThe_strict_additional_properties_gate_reports_the_specCases')]
    public function the_strict_additional_properties_gate_reports_the_spec(
        StrictAdditionalPropertiesMode $mode,
        ?int $expectedExit,
        string $severity,
    ): void {
        $tracker = new StrictAdditionalPropertiesTracker();
        $tracker->recordOn(self::SPEC, 'PUT', '/signed-url', '200', 'application/json', ['/trace_id' => 'trace_id']);

        $stderr = '';
        $exitCode = null;
        $this->notify($this->subscriber(
            strictAdditionalPropertiesTracker: $tracker,
            strictAdditionalPropertiesMode: $mode,
            stderr: $stderr,
            exitCode: $exitCode,
        ));

        $this->assertSame($expectedExit, $exitCode);
        $this->assertStringContainsString('[OpenAPI Strict Additional Properties] ' . $severity, $stderr);
        $this->assertStringContainsString('/trace_id', $stderr);
    }

    /**
     * @param-out string $stderr
     * @param-out null|int $exitCode
     */
    private function subscriber(
        ?string $htmlOutput = null,
        ?string $junitOutput = null,
        ?string $jsonOutput = null,
        ?CoverageBaseline $coverageBaseline = null,
        ?string $coverageBaselineGeneratePath = null,
        StrictRequiredMode $strictRequiredMode = StrictRequiredMode::Off,
        ?StrictAdditionalPropertiesTracker $strictAdditionalPropertiesTracker = null,
        StrictAdditionalPropertiesMode $strictAdditionalPropertiesMode = StrictAdditionalPropertiesMode::Off,
        string &$stderr = '',
        ?int &$exitCode = null,
    ): CoverageReportSubscriber {
        return new CoverageReportSubscriber(
            specs: [self::SPEC],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            junitOutput: $junitOutput,
            jsonOutput: $jsonOutput,
            htmlOutput: $htmlOutput,
            strictRequiredMode: $strictRequiredMode,
            strictAdditionalPropertiesTracker: $strictAdditionalPropertiesTracker ?? new StrictAdditionalPropertiesTracker(),
            strictAdditionalPropertiesMode: $strictAdditionalPropertiesMode,
            coverageBaseline: $coverageBaseline,
            coverageBaselineGeneratePath: $coverageBaselineGeneratePath,
        );
    }

    private function notify(CoverageReportSubscriber $subscriber): void
    {
        ob_start();

        try {
            $subscriber->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
        } finally {
            ob_end_clean();
        }
    }
}
