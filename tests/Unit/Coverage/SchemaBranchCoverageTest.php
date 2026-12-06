<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\Coverage\SdkExerciseCoverageTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;

use function array_key_exists;
use function array_reverse;
use function count;
use function file_exists;
use function file_get_contents;
use function getenv;
use function glob;
use function in_array;
use function is_array;
use function json_decode;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function putenv;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Issue #742 (nullable increment): the report names every nullable location
 * the validated responses only ever returned one way, identically for a
 * sequential run and for the same work split across parallel workers.
 *
 * @phpstan-type Exchange array{spec: string, path: string, body: mixed, contentType?: string, status?: int}
 */
final class SchemaBranchCoverageTest extends TestCase
{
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
        $this->startProcess();
        $this->dir = sys_get_temp_dir() . '/gesso-schema-branches-' . uniqid('', true);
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

    /** @return iterable<string, array{string, string}> */
    public static function provideA_nullable_property_only_returned_as_a_string_is_listed_until_a_null_arrivesCases(): iterable
    {
        yield 'OpenAPI 3.0 nullable keyword' => ['schema-branches-3.0', '/properties/nickname/nullable'];
        yield 'OpenAPI 3.2 type list' => ['schema-branches-3.2', '/properties/nickname/type'];
    }

    #[Test]
    #[DataProvider('provideA_nullable_property_only_returned_as_a_string_is_listed_until_a_null_arrivesCases')]
    public function a_nullable_property_only_returned_as_a_string_is_listed_until_a_null_arrives(string $spec, string $pointer): void
    {
        $string = ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']];
        $absent = ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 2]];
        $null = ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 3, 'nickname' => null]];
        $row = [
            'endpoint' => 'GET /pet',
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'schema_pointer' => $pointer,
            'kind' => 'nullable',
            'seen' => ['non_null'],
            'unseen' => ['null'],
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [$console, $json] = $this->{$mode}($spec, [$string]);
            $this->assertSame(self::block(1, 1, [$row]), $json[$spec]['schema_branches'], $mode);
            $this->assertStringContainsString(
                "Schema branches: 1 of 1 observed location(s) were only ever seen one way\n"
                . "  GET /pet  200  application/json\n"
                . "    {$pointer}  nullable: never null\n",
                $console,
                $mode,
            );

            [, $json] = $this->{$mode}($spec, [$string, $absent]);
            $this->assertSame(self::block(1, 1, [$row]), $json[$spec]['schema_branches'], "{$mode}: an absent property is not a null");

            [$console, $json] = $this->{$mode}($spec, [$string, $absent, $null]);
            $this->assertSame(self::block(1, 0, []), $json[$spec]['schema_branches'], $mode);
            $this->assertStringContainsString("Schema branches: all 1 observed location(s) were seen both ways\n", $console, $mode);
        }
    }

    #[Test]
    public function responses_the_validator_did_not_accept_as_json_never_clear_the_row(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']],
            // fails: `id` is required
            ['spec' => $spec, 'path' => '/pet', 'body' => ['nickname' => null]],
            // skipped by the default 5\d\d skip pattern
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => null], 'status' => 503],
            // media type without a schema
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => null], 'contentType' => 'application/vnd.untyped+json'],
            // form body
            ['spec' => $spec, 'path' => '/pet', 'body' => 'id=1&nickname=', 'contentType' => 'application/x-www-form-urlencoded'],
            // itemSchema stream
            ['spec' => $spec, 'path' => '/pet', 'body' => "{\"id\":1,\"nickname\":null}\n", 'contentType' => 'application/jsonl'],
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [, $json] = $this->{$mode}($spec, $exchanges);
            $block = $json[$spec]['schema_branches'];
            $this->assertIsArray($block);
            $this->assertSame(1, $block['locations_observed'], $mode);
            $this->assertSame(1, $block['locations_one_sided'], $mode);
        }
    }

    #[Test]
    public function the_root_is_observed_for_a_literal_null_body_but_not_for_an_absent_one(): void
    {
        $spec = 'schema-branches-3.2';
        $rootRow = static fn(array $seen, array $unseen): array => [
            'endpoint' => 'GET /maybe',
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'schema_pointer' => '/type',
            'kind' => 'nullable',
            'seen' => $seen,
            'unseen' => $unseen,
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [$console, $json] = $this->{$mode}($spec, [['spec' => $spec, 'path' => '/maybe', 'body' => null]]);
            $this->assertSame(self::block(0, 0, []), $json[$spec]['schema_branches'], "{$mode}: an absent body fails");
            $this->assertStringContainsString("Schema branches: no schema location observed\n", $console, $mode);

            [, $json] = $this->{$mode}($spec, [['spec' => $spec, 'path' => '/maybe', 'body' => DecodedBody::present(null)]]);
            $this->assertSame(self::block(1, 1, [$rootRow(['null'], ['non_null'])]), $json[$spec]['schema_branches'], $mode);

            // a legacy `[]` is validated as `{}`, which is a non-null root
            [, $json] = $this->{$mode}($spec, [['spec' => $spec, 'path' => '/maybe', 'body' => []]]);
            $this->assertSame(self::block(1, 1, [$rootRow(['non_null'], ['null'])]), $json[$spec]['schema_branches'], $mode);
        }
    }

    #[Test]
    public function a_default_the_validator_fills_in_is_not_an_observed_null(): void
    {
        $spec = 'schema-branches-3.2';
        $row = [
            'endpoint' => 'GET /defaulted',
            'status_key' => '200',
            'content_type_key' => 'application/json',
            'schema_pointer' => '/properties/nickname/type',
            'kind' => 'nullable',
            'seen' => ['non_null'],
            'unseen' => ['null'],
        ];

        foreach (['sequential', 'merge'] as $mode) {
            [, $json] = $this->{$mode}($spec, [
                // `default: null` must not turn an absent `nickname` into a null one
                ['spec' => $spec, 'path' => '/defaulted', 'body' => DecodedBody::decodeJson('{}')],
                ['spec' => $spec, 'path' => '/defaulted', 'body' => DecodedBody::decodeJson('{"nickname":"Rex"}')],
            ]);
            $this->assertSame(self::block(1, 1, [$row]), $json[$spec]['schema_branches'], $mode);
        }
    }

    #[Test]
    public function a_spec_with_sdk_results_but_no_http_result_still_carries_the_block(): void
    {
        $spec = 'schema-branches-3.2';
        [, $json] = $this->sequential($spec, []);

        $this->assertIsArray($json[$spec]);
        $this->assertSame([], $json[$spec]['endpoints'], 'no HTTP figures are invented');
        $this->assertSame(0, $json[$spec]['aggregates']['endpoint_total']);
        $this->assertSame(self::block(0, 0, []), $json[$spec]['schema_branches']);
    }

    #[Test]
    public function control_characters_are_escaped_in_the_console_but_exact_in_json(): void
    {
        $pointer = "/properties/a\nb\e[31m/type";
        $branches = new SchemaBranchTracker();
        $branches->recordOn('schema-branches-3.2', 'GET', "/pet\r", '200', 'application/json', [
            $pointer => ['kind' => 'nullable', 'outcomes' => ['non_null' => true, 'null' => false]],
        ]);
        $results = $branches->attachTo(['schema-branches-3.2' => (new OpenApiCoverageTracker())->computeCoverageOn('schema-branches-3.2')], 0);

        $console = ConsoleCoverageRenderer::render($results);
        $this->assertStringContainsString("  GET /pet\\x0D  200  application/json\n    /properties/a\\x0Ab\\x1B[31m/type  nullable: never null\n", $console);
        $this->assertStringNotContainsString("\e", $console);

        $json = json_decode(JsonCoverageRenderer::render($results), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        $this->assertSame($pointer, $json['specs']['schema-branches-3.2']['schema_branches']['one_sided'][0]['schema_pointer']);
    }

    #[Test]
    public function list_items_are_observed_at_the_items_pointer(): void
    {
        $spec = 'schema-branches-3.2';
        [, $json] = $this->sequential($spec, [
            ['spec' => $spec, 'path' => '/pets', 'body' => [['id' => 1, 'nickname' => 'Rex'], ['id' => 2, 'nickname' => 'Fido']]],
        ]);
        $block = $json[$spec]['schema_branches'];
        $this->assertIsArray($block);
        $this->assertSame('/items/properties/nickname/type', $block['one_sided'][0]['schema_pointer']);

        [, $json] = $this->sequential($spec, [
            ['spec' => $spec, 'path' => '/pets', 'body' => [['id' => 1, 'nickname' => 'Rex'], ['id' => 2, 'nickname' => null]]],
        ]);
        $this->assertSame(self::block(1, 0, []), $json[$spec]['schema_branches'], 'one body can show both sides');
    }

    #[Test]
    public function workers_that_each_saw_one_side_merge_into_no_row_in_either_sidecar_order(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']],
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 2, 'nickname' => null]],
            ['spec' => $spec, 'path' => '/maybe', 'body' => ['nickname' => 'Rex']],
        ];

        [, $forward] = $this->merge($spec, $exchanges);
        [, $reversed] = $this->merge($spec, array_reverse($exchanges));

        $this->assertSame($forward[$spec]['schema_branches'], $reversed[$spec]['schema_branches']);
        $block = $forward[$spec]['schema_branches'];
        $this->assertIsArray($block);
        $this->assertSame(3, $block['locations_observed']);
        $this->assertSame(['/properties/nickname/type', '/type'], [$block['one_sided'][0]['schema_pointer'], $block['one_sided'][1]['schema_pointer']]);
        $this->assertCount(2, $block['one_sided']);
    }

    #[Test]
    public function a_worker_without_observations_is_counted_and_named(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']],
            ['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 2, 'nickname' => null]],
        ];

        [, $json, $stderr] = $this->merge($spec, $exchanges, recordingWorkers: [0]);

        $block = $json[$spec]['schema_branches'];
        $this->assertIsArray($block);
        $this->assertSame(1, $block['workers_missing']);
        $this->assertSame(1, $block['locations_one_sided']);
        $this->assertStringContainsString(
            "[Gesso] NOTE: 1 worker sidecar(s) carry no schema-branch observations; the schema-branch report covers the other workers only.\n",
            $stderr,
        );
    }

    #[Test]
    public function the_report_is_off_by_default(): void
    {
        $spec = 'schema-branches-3.2';
        $exchanges = [['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']]];

        foreach (['sequential', 'merge'] as $mode) {
            [$console, $json, $stderr, $sidecars] = $this->{$mode}($spec, $exchanges, recordingWorkers: []);
            $this->assertIsArray($json[$spec]);
            $this->assertArrayNotHasKey('schema_branches', $json[$spec], $mode);
            $this->assertStringNotContainsString('Schema branches', $console . $stderr, $mode);
            foreach ($sidecars as $sidecar) {
                $this->assertArrayNotHasKey('schemaBranches', $sidecar);
            }
        }
    }

    #[Test]
    public function the_summary_console_mode_leaves_the_block_out(): void
    {
        $spec = 'schema-branches-3.2';
        [$console] = $this->sequential($spec, [['spec' => $spec, 'path' => '/pet', 'body' => ['id' => 1, 'nickname' => 'Rex']]], mode: ConsoleOutput::SUMMARY);

        $this->assertStringNotContainsString('Schema branches', $console);
    }

    #[Test]
    public function the_console_block_stops_after_twenty_sorted_rows(): void
    {
        $branches = new SchemaBranchTracker();
        $rows = [];
        for ($i = 0; $i < 22; $i++) {
            $rows[sprintf('/properties/p%02d/type', $i)] = ['kind' => 'nullable', 'outcomes' => ['non_null' => true, 'null' => false]];
        }
        $branches->recordOn('schema-branches-3.2', 'GET', '/pet', '200', 'application/json', $rows);
        $results = $branches->attachTo(['schema-branches-3.2' => (new OpenApiCoverageTracker())->computeCoverageOn('schema-branches-3.2')], 0);

        $console = ConsoleCoverageRenderer::render($results);

        $this->assertStringContainsString("Schema branches: 22 of 22 observed location(s) were only ever seen one way\n  GET /pet  200  application/json\n    /properties/p00/type  nullable: never null\n", $console);
        $this->assertStringContainsString("    /properties/p19/type  nullable: never null\n  ... 2 more (see `schema_branches.one_sided` in the JSON report)\n", $console);
        $this->assertStringNotContainsString('/properties/p20/', $console);
    }

    /**
     * @param list<array<string, mixed>> $oneSided
     *
     * @return array<string, mixed>
     */
    private static function block(int $observed, int $oneSidedCount, array $oneSided, int $workersMissing = 0): array
    {
        return [
            'locations_observed' => $observed,
            'locations_one_sided' => $oneSidedCount,
            'workers_missing' => $workersMissing,
            'one_sided' => $oneSided,
        ];
    }

    /**
     * @param list<Exchange> $exchanges
     */
    private function validate(array $exchanges, bool $recording): void
    {
        SchemaBranchTracker::current()->setRecording($recording);
        $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
        foreach ($exchanges as $exchange) {
            $validator->validate(
                $exchange['spec'],
                'GET',
                $exchange['path'],
                $exchange['status'] ?? 200,
                $exchange['body'],
                $exchange['contentType'] ?? 'application/json',
            );
        }
    }

    /**
     * @param list<Exchange> $exchanges
     * @param null|list<int> $recordingWorkers null records everything; `[]` leaves the feature off
     *
     * @return array{string, array<string, mixed>, string, list<array<string, mixed>>}
     */
    private function sequential(string $spec, array $exchanges, ?array $recordingWorkers = null, ConsoleOutput $mode = ConsoleOutput::DEFAULT): array
    {
        $this->cleanOutputs();
        $this->startProcess();
        $this->validate($exchanges, $recordingWorkers === null);
        $stderr = '';
        $subscriber = new CoverageReportSubscriber(
            specs: [$spec],
            outputFile: null,
            consoleOutput: $mode,
            githubSummaryPath: null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
            exitHandler: static function (): void {},
            jsonOutput: $this->dir . '/coverage.json',
        );
        ob_start();
        $subscriber->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
        $console = (string) ob_get_clean();

        return [$console, $this->specsOf($this->dir . '/coverage.json'), $stderr, []];
    }

    /**
     * One exchange per worker, each written through the subscriber's worker path.
     *
     * @param list<Exchange> $exchanges
     * @param null|list<int> $recordingWorkers indexes of the workers with the feature on; null = all
     *
     * @return array{string, array<string, mixed>, string, list<array<string, mixed>>}
     */
    private function merge(string $spec, array $exchanges, ?array $recordingWorkers = null): array
    {
        $this->cleanOutputs();
        $sidecars = [];
        foreach ($exchanges as $i => $exchange) {
            $this->startProcess();
            $recording = $recordingWorkers === null || in_array($i, $recordingWorkers, true);
            $this->validate([$exchange], $recording);
            putenv('GESSO_SIDECAR_TOKEN=w' . $i);
            (new CoverageReportSubscriber(
                specs: [$spec],
                outputFile: null,
                consoleOutput: ConsoleOutput::DEFAULT,
                githubSummaryPath: null,
                stderrWriter: static function (): void {},
                sidecarDir: $this->dir . '/sidecars',
            ))->notify((new ReflectionClass(ExecutionFinished::class))->newInstanceWithoutConstructor());
            putenv('GESSO_SIDECAR_TOKEN');
        }
        foreach (glob($this->dir . '/sidecars/*.json') ?: [] as $file) {
            $decoded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            $sidecars[] = $decoded;
        }
        $this->assertCount(count($exchanges), $sidecars);

        $this->startProcess();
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
            'sidecar_dir' => $this->dir . '/sidecars',
            'spec_base_path' => __DIR__ . '/../../fixtures/specs',
            'specs' => [$spec],
            'json_output' => $this->dir . '/coverage.json',
            'console_output' => ConsoleOutput::DEFAULT->value,
            'github_step_summary' => '',
            'cleanup' => false,
        ]);

        return [$stdout, $this->specsOf($this->dir . '/coverage.json'), $stderr, $sidecars];
    }

    /** @return array<string, mixed> */
    private function specsOf(string $file): array
    {
        $this->assertFileExists($file);
        $decoded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertTrue(array_key_exists('specs', $decoded) && is_array($decoded['specs']));

        /** @var array<string, mixed> */
        return $decoded['specs'];
    }

    private function cleanOutputs(): void
    {
        foreach ([$this->dir . '/coverage.json', ...(glob($this->dir . '/sidecars/*.json') ?: [])] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    /** A fresh process, as a sequential run or one worker starts it. */
    private function startProcess(): void
    {
        $this->resetProcessState();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    private function resetProcessState(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        StrictRequiredTracker::resetCurrent();
        StrictAdditionalPropertiesTracker::resetCurrent();
        SdkExerciseCoverageTracker::resetCurrent();
        SchemaBranchTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        Deprecations::resetForTesting();
    }
}
