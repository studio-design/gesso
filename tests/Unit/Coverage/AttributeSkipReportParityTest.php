<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use Closure;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\CoverageSidecarWriter;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function dirname;
use function file_exists;
use function file_get_contents;
use function glob;
use function in_array;
use function is_dir;
use function json_decode;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Issue #741: a sequential run and the merge of the same work split across
 * workers list the same `#[SkipOpenApi]` skips.
 */
final class AttributeSkipReportParityTest extends TestCase
{
    private const SPEC = 'petstore-3.0';
    private string $sidecarDir = '';
    private string $outputFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiCoverageTracker::resetCurrent();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        Deprecations::resetForTesting();

        $base = sys_get_temp_dir() . '/gesso-attribute-skips-' . uniqid('', true);
        $this->sidecarDir = $base . '/sidecars';
        $this->outputFile = $base . '/coverage-report.md';
        mkdir($this->sidecarDir, 0o755, recursive: true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->outputFile, $this->jsonFile(), ...(glob($this->sidecarDir . '/*.json') ?: [])] as $path) {
            if (file_exists($path)) {
                @unlink($path);
            }
        }
        if (is_dir($this->sidecarDir)) {
            @rmdir($this->sidecarDir);
            @rmdir(dirname($this->sidecarDir));
        }
        OpenApiCoverageTracker::resetCurrent();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        Deprecations::resetForTesting();
        parent::tearDown();
    }

    /**
     * Every HTTP call was skipped. The SDK half still yields per-spec results,
     * so the reports are written, and each of them must carry the skips.
     */
    #[Test]
    public function a_skip_only_run_carries_the_skips_into_every_report_of_both_paths(): void
    {
        $block = "Skipped by #[SkipOpenApi]: 3 request(s)\n"
            . "  GET /v1/pets  x1  (no reason)\n"
            . "  GET /v1/pets  x1  legacy shape\n"
            . "  (no matching operation)  x1  OAuth callback\n";

        foreach (['sequential', 'merge'] as $path) {
            [$console] = $this->{$path}(self::skipOnlyWorkers());
            $this->assertStringContainsString($block, $console, $path);
            $this->assertStringContainsString('#### Skipped by #[SkipOpenApi]', (string) file_get_contents($this->outputFile), $path);
            /** @var array{aggregate: array{attribute_skipped_requests: int}} $json */
            $json = json_decode((string) file_get_contents($this->jsonFile()), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(3, $json['aggregate']['attribute_skipped_requests'], $path);
            $this->cleanOutputs();

            [$summary] = $this->{$path}(self::skipOnlyWorkers(), ConsoleOutput::SUMMARY);
            $this->assertStringContainsString(', 3 requests skipped by #[SkipOpenApi], gate ', $summary, $path);
            $this->cleanOutputs();
        }
    }

    /**
     * Skips are not HTTP validation: a configured HTTP threshold still reports
     * GSO406, as it does for a run with no observation at all.
     */
    #[Test]
    public function a_skip_only_run_still_reports_that_no_contract_coverage_was_recorded(): void
    {
        foreach (['sequential', 'merge'] as $path) {
            [, $stderr] = $this->{$path}(self::skipOnlyWorkers(), minEndpointCoverage: 50.0);
            $this->assertStringContainsString('[GSO406] no contract test coverage was recorded', $stderr, $path);
            $this->cleanOutputs();
        }
    }

    #[Test]
    public function a_mixed_run_lists_the_skips_in_the_report_of_both_paths(): void
    {
        $workers = [
            static function (OpenApiCoverageTracker $t): void {
                $t->recordResponseOn(self::SPEC, 'GET', '/v1/pets', '200', 'application/json', schemaValidated: true);
            },
            static function (OpenApiCoverageTracker $t): void {
                $t->recordAttributeSkipOn(self::SPEC, 'GET', '/v1/pets/{petId}', 'legacy shape');
                $t->recordAttributeSkipOn(self::SPEC, 'GET', '/v1/pets/{petId}', 'legacy shape');
            },
        ];
        $expected = "Skipped by #[SkipOpenApi]: 2 request(s)\n"
            . "  GET /v1/pets/{petId}  x2  legacy shape\n";

        [$sequential, $sequentialStderr] = $this->sequential($workers);
        [$merged, $mergeStderr] = $this->merge($workers);

        $this->assertStringContainsString("  ✗ GET /v1/pets/{petId}  (0/2 responses, 2 requests skipped by #[SkipOpenApi])\n", $sequential);
        $this->assertStringContainsString($expected, $sequential);
        $this->assertStringContainsString($expected, $merged);
        $this->assertStringNotContainsString('no contract validation ran', $sequentialStderr . $mergeStderr);
    }

    #[Test]
    public function an_unmatched_only_run_lists_the_skips_in_both_paths(): void
    {
        $workers = [
            static function (OpenApiCoverageTracker $t): void {
                $t->recordResponseOn(self::SPEC, 'GET', '/v1/pets', '200', 'application/json', schemaValidated: true);
                $t->recordAttributeSkipOn(self::SPEC, null, null, 'webhook receiver');
            },
            static function (OpenApiCoverageTracker $t): void {
                $t->recordAttributeSkipOn(self::SPEC, null, null, 'webhook receiver');
            },
        ];
        $expected = "Skipped by #[SkipOpenApi]: 2 request(s)\n"
            . "  (no matching operation)  x2  webhook receiver\n";

        [$sequential] = $this->sequential($workers);
        [$merged] = $this->merge($workers);

        $this->assertStringContainsString($expected, $sequential);
        $this->assertStringContainsString($expected, $merged);
    }

    #[Test]
    public function an_older_worker_makes_the_merged_counts_a_lower_bound(): void
    {
        $workers = [
            static function (OpenApiCoverageTracker $t): void {
                $t->recordResponseOn(self::SPEC, 'GET', '/v1/pets', '200', 'application/json', schemaValidated: true);
            },
            static function (OpenApiCoverageTracker $t): void {
                $t->recordAttributeSkipOn(self::SPEC, 'GET', '/v1/pets', '');
            },
        ];

        [, $stderr] = $this->merge($workers, olderWorkers: [0]);

        $this->assertStringContainsString(
            "[Gesso] NOTE: 1 of 2 worker sidecar(s) carry no #[SkipOpenApi] record (written by an older Gesso), so the skipped-request counts are a lower bound.\n",
            $stderr,
        );
    }

    #[Test]
    public function current_workers_with_no_skips_print_no_lower_bound_note(): void
    {
        $worker = static function (OpenApiCoverageTracker $t): void {
            $t->recordResponseOn(self::SPEC, 'GET', '/v1/pets', '200', 'application/json', schemaValidated: true);
        };

        [$merged, $stderr] = $this->merge([$worker, $worker]);

        $this->assertStringNotContainsString('#[SkipOpenApi]', $merged . $stderr);
    }

    /** @return list<Closure(OpenApiCoverageTracker): void> */
    private static function skipOnlyWorkers(): array
    {
        return [
            static function (OpenApiCoverageTracker $t): void {
                $t->recordAttributeSkipOn(self::SPEC, 'GET', '/v1/pets', '');
            },
            static function (OpenApiCoverageTracker $t): void {
                $t->recordAttributeSkipOn(self::SPEC, 'GET', '/v1/pets', 'legacy shape');
                $t->recordAttributeSkipOn(self::SPEC, null, null, 'OAuth callback');
            },
        ];
    }

    private function jsonFile(): string
    {
        return dirname($this->sidecarDir) . '/coverage.json';
    }

    private function cleanOutputs(): void
    {
        foreach ([$this->outputFile, $this->jsonFile(), ...(glob($this->sidecarDir . '/*.json') ?: [])] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @param list<Closure(OpenApiCoverageTracker): void> $workers
     *
     * @return array{string, string} stdout, stderr
     */
    private function sequential(array $workers, ConsoleOutput $mode = ConsoleOutput::DEFAULT, ?float $minEndpointCoverage = null): array
    {
        $tracker = new OpenApiCoverageTracker();
        foreach ($workers as $worker) {
            $worker($tracker);
        }
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: [self::SPEC],
            outputFile: $this->outputFile,
            consoleOutput: $mode,
            githubSummaryPath: null,
            coverageTracker: $tracker,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            minEndpointCoverage: $minEndpointCoverage,
            exitHandler: static function (): void {},
            jsonOutput: $this->jsonFile(),
            sdkExerciseCoverageTracker: new SdkExerciseCoverageTracker(),
        );

        ob_start();
        $subscriber->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
        $stdout = (string) ob_get_clean();

        return [$stdout, $stderr];
    }

    /**
     * @param list<Closure(OpenApiCoverageTracker): void> $workers
     * @param list<int> $olderWorkers workers whose sidecar predates the skip record
     *
     * @return array{string, string} stdout, stderr
     */
    private function merge(array $workers, ConsoleOutput $mode = ConsoleOutput::DEFAULT, ?float $minEndpointCoverage = null, array $olderWorkers = []): array
    {
        foreach ($workers as $i => $worker) {
            $tracker = new OpenApiCoverageTracker();
            $worker($tracker);
            $coverage = $tracker->exportStateOn();
            if (in_array($i, $olderWorkers, true)) {
                unset($coverage['attributeSkips']);
            }
            CoverageSidecarWriter::write($this->sidecarDir, (string) ($i + 1), CoverageSidecarEnvelope::build(
                coverageState: $coverage,
                strictRequiredState: (new StrictRequiredTracker())->exportStateOn(),
                strictAdditionalPropertiesState: (new StrictAdditionalPropertiesTracker())->exportStateOn(),
                sdkExerciseState: (new SdkExerciseCoverageTracker())->exportStateOn(),
                deprecationsState: ['version' => Deprecations::STATE_VERSION, 'deprecations' => []],
            ));
        }

        $stdout = '';
        $stderr = '';
        (new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static function (string $msg) use (&$stdout): void {
                $stdout .= $msg;
            },
        ))->run([
            'sidecar_dir' => $this->sidecarDir,
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => [self::SPEC],
            'output_file' => $this->outputFile,
            'json_output' => $this->jsonFile(),
            'console_output' => $mode->value,
            'github_step_summary' => '',
            'min_endpoint_coverage' => $minEndpointCoverage,
            'cleanup' => false,
        ]);

        return [$stdout, $stderr];
    }
}
