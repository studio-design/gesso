<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;

use function array_map;
use function count;
use function file_exists;
use function file_get_contents;
use function getenv;
use function glob;
use function in_array;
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
 * Issue #1015: the test index in the JSON report, identical for a sequential
 * run and for the same tests split across parallel workers, and absent
 * unless asked for.
 *
 * @phpstan-type Exchange array{test: ?string, path: string, status: int, body: mixed}
 */
final class TestIndexCoverageTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    private const string SPEC = 'test-index';
    private string $dir = '';

    /** @var array<string, false|string> */
    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['TEST_TOKEN', 'GESSO_SIDECAR_TOKEN', 'GESSO_RUN_ID'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
        $this->dir = sys_get_temp_dir() . '/gesso-test-index-' . uniqid('', true);
        mkdir($this->dir . '/sidecars', 0o755, recursive: true);
    }

    protected function tearDown(): void
    {
        $this->cleanOutputs();
        @rmdir($this->dir . '/sidecars');
        @rmdir($this->dir);
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->resetProcessState();
        parent::tearDown();
    }

    #[Test]
    public function the_block_is_the_same_for_a_sequential_and_a_merged_run(): void
    {
        $exchanges = [
            ['test' => 'test_pet_allowed', 'path' => '/pets', 'status' => 200, 'body' => ['id' => 1]],
            ['test' => 'test_pet_denied', 'path' => '/pets', 'status' => 403, 'body' => ['message' => 'no']],
            ['test' => 'test_cats', 'path' => '/cats', 'status' => 200, 'body' => ['id' => 2]],
            ['test' => null, 'path' => '/cats', 'status' => 200, 'body' => ['id' => 3]],
        ];
        $test = static fn(string $method): array => ['class' => 'App\Tests\TraceTest', 'method' => $method, 'data_provider' => false];
        $expected = [
            'truncated' => false,
            'workers_missing' => 0,
            'observations_without_test' => 1,
            'entries' => [
                ['endpoint' => 'GET /cats', 'status_key' => '200', 'content_type_key' => 'application/json', 'truncated' => false, 'tests' => [$test('test_cats')]],
                ['endpoint' => 'GET /pets', 'status_key' => '200', 'content_type_key' => 'application/json', 'truncated' => false, 'tests' => [$test('test_pet_allowed')]],
                ['endpoint' => 'GET /pets', 'status_key' => '403', 'content_type_key' => 'application/json', 'truncated' => false, 'tests' => [$test('test_pet_denied')]],
            ],
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [$json, $stderr] = $this->{$mode}($exchanges);
            $this->assertSame($expected, $json['test_index'] ?? null, $mode);
            $this->assertStringNotContainsString('carry no test index', $stderr, $mode);
        }
    }

    #[Test]
    public function a_recording_run_with_nothing_indexed_still_has_the_block(): void
    {
        [$json] = $this->sequential([]);

        $this->assertSame(['truncated' => false, 'workers_missing' => 0, 'observations_without_test' => 0, 'entries' => []], $json['test_index'] ?? null);
    }

    #[Test]
    public function the_index_is_off_by_default(): void
    {
        $exchanges = [['test' => 'test_a', 'path' => '/pets', 'status' => 200, 'body' => ['id' => 1]]];

        foreach (['sequential', 'merge'] as $mode) {
            [$json, , $sidecars] = $this->{$mode}($exchanges, recordingWorkers: []);
            $this->assertArrayNotHasKey('test_index', $json, $mode);
            foreach ($sidecars as $sidecar) {
                $this->assertArrayNotHasKey('testIndex', $sidecar);
            }
        }
    }

    #[Test]
    public function a_worker_without_the_half_is_counted_and_named(): void
    {
        $exchanges = [
            ['test' => 'test_a', 'path' => '/pets', 'status' => 200, 'body' => ['id' => 1]],
            ['test' => 'test_b', 'path' => '/pets', 'status' => 403, 'body' => ['message' => 'no']],
        ];

        [$json, $stderr, $sidecars] = $this->merge($exchanges, recordingWorkers: [0]);

        $this->assertSame(1, $json['test_index']['workers_missing'] ?? null);
        $this->assertCount(1, $json['test_index']['entries']);
        $this->assertSame([true, false], array_map(static fn(array $sidecar): bool => isset($sidecar['testIndex']), $sidecars));
        $this->assertStringContainsString(
            "[Gesso] NOTE: 1 worker sidecar(s) carry no test index; the test index covers the other workers only.\n",
            $stderr,
        );
    }

    /** Hits, states and aggregates do not depend on the index, and a reader that ignores the half sees the same coverage. */
    #[Test]
    public function the_rest_of_the_report_is_the_same_with_the_index_on_or_off(): void
    {
        $exchanges = [
            ['test' => 'test_a', 'path' => '/pets', 'status' => 200, 'body' => ['id' => 1]],
            ['test' => 'test_a', 'path' => '/pets', 'status' => 200, 'body' => ['id' => 1]],
            ['test' => 'test_b', 'path' => '/ranged', 'status' => 201, 'body' => ['id' => 1]],
            ['test' => null, 'path' => '/pets', 'status' => 503, 'body' => null],
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [$on] = $this->{$mode}($exchanges);
            [$off] = $this->{$mode}($exchanges, recordingWorkers: []);
            $this->assertArrayHasKey('test_index', $on, $mode);
            unset($on['test_index']);
            $this->assertSame($off, $on, $mode);
        }
    }

    /**
     * @param list<Exchange> $exchanges
     */
    private function validate(array $exchanges, bool $recording): void
    {
        $tracker = TestIndexTracker::current();
        $tracker->setRecording($recording);
        $validator = new OpenApiResponseValidator();
        foreach ($exchanges as $exchange) {
            if ($exchange['test'] === null) {
                $tracker->leaveTest();
            } else {
                $tracker->enterTest('App\Tests\TraceTest', $exchange['test'], false);
            }
            $validator->validate(self::SPEC, 'GET', $exchange['path'], $exchange['status'], DecodedBody::present($exchange['body']), 'application/json');
        }
        $tracker->leaveTest();
    }

    /**
     * @param list<Exchange> $exchanges
     * @param null|list<int> $recordingWorkers null records everything; `[]` leaves the feature off
     *
     * @return array{array<string, mixed>, string, list<array<string, mixed>>}
     */
    private function sequential(array $exchanges, ?array $recordingWorkers = null): array
    {
        $this->cleanOutputs();
        $this->startProcess();
        $this->validate($exchanges, $recordingWorkers === null);
        $stderr = '';
        $subscriber = (new CoverageReportSubscriber(
            specs: [self::SPEC],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            exitHandler: static function (): void {},
            jsonOutput: $this->dir . '/coverage.json',
        ));
        ob_start();
        $subscriber->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
        ob_end_clean();

        return [$this->specOf($this->dir . '/coverage.json'), $stderr, []];
    }

    /**
     * One exchange per worker, each written through the subscriber's worker path.
     *
     * @param list<Exchange> $exchanges
     * @param null|list<int> $recordingWorkers indexes of the workers with the feature on; null = all
     *
     * @return array{array<string, mixed>, string, list<array<string, mixed>>}
     */
    private function merge(array $exchanges, ?array $recordingWorkers = null): array
    {
        $this->cleanOutputs();
        foreach ($exchanges as $i => $exchange) {
            $this->startProcess();
            $this->validate([$exchange], $recordingWorkers === null || in_array($i, $recordingWorkers, true));
            putenv('GESSO_SIDECAR_TOKEN=w' . $i);
            (new CoverageReportSubscriber(
                specs: [self::SPEC],
                outputFile: null,
                consoleOutput: ConsoleOutput::DEFAULT,
                githubSummaryPath: null,
                stderrWriter: static function (): void {},
                sidecarDir: $this->dir . '/sidecars',
            ))->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
            putenv('GESSO_SIDECAR_TOKEN');
        }
        $sidecars = [];
        foreach (glob($this->dir . '/sidecars/*.json') ?: [] as $file) {
            $decoded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            $sidecars[] = $decoded;
        }
        $this->assertCount(count($exchanges), $sidecars);

        $this->startProcess();
        $stderr = '';
        (new CoverageMergeCommand(
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            stdoutWriter: static function (): void {},
        ))->run([
            'sidecar_dir' => $this->dir . '/sidecars',
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => [self::SPEC],
            'json_output' => $this->dir . '/coverage.json',
            'console_output' => ConsoleOutput::DEFAULT->value,
            'github_step_summary' => '',
            'cleanup' => false,
        ]);

        return [$this->specOf($this->dir . '/coverage.json'), $stderr, $sidecars];
    }

    /** @return array<string, mixed> */
    private function specOf(string $file): array
    {
        $this->assertFileExists($file);
        $decoded = self::assertMatchesPublishedSchema('coverage', (string) file_get_contents($file));
        $spec = $decoded['specs'][self::SPEC] ?? null;
        $this->assertIsArray($spec);

        /** @var array<string, mixed> $spec */
        return $spec;
    }

    private function cleanOutputs(): void
    {
        foreach ([$this->dir . '/coverage.json', ...(glob($this->dir . '/sidecars/*.json') ?: [])] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    private function startProcess(): void
    {
        $this->resetProcessState();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    private function resetProcessState(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        TestIndexTracker::resetCurrent();
        OpenApiSpecLoader::reset();
    }
}
