<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Extension\ChildProcessExtension;
use Studio\Gesso\Tests\Integration\Fixture\TestIndex\TraceTest;

use function array_column;
use function array_map;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function implode;
use function interface_exists;
use function is_dir;
use function is_resource;
use function json_decode;
use function mkdir;
use function preg_quote;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sprintf;
use function str_contains;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

/**
 * Issue #1015 end to end: PHPUnit runs {@see TraceTest}, after a PHPT test,
 * with the extension and `coverage.test_index` on, and the `--filter` built from the index
 * reruns exactly the tests it names.
 */
final class TestIndexIntegrationTest extends TestCase
{
    private const string CLASS_NAME = 'Studio\Gesso\Tests\Integration\Fixture\TestIndex\TraceTest';
    private string $repoRoot = '';
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = realpath(__DIR__ . '/../..') ?: __DIR__ . '/../..';
        $this->dir = sys_get_temp_dir() . '/gesso-test-index-' . uniqid('', true);
        mkdir($this->dir . '/sidecars', 0o755, recursive: true);
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dir . '/sidecars/*') ?: []), ...(glob($this->dir . '/.phpunit.cache/*') ?: []), ...(glob($this->dir . '/*.*') ?: [])] as $path) {
            @unlink($path);
        }
        foreach ([$this->dir . '/sidecars', $this->dir . '/.phpunit.cache', $this->dir] as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function provideA_test_aborted_in_set_up_leaves_no_context_behindCases(): iterable
    {
        yield 'skipped in setUp()' => ['SkippedInSetUpTest'];
        yield 'errored in setUp()' => ['ErroredInSetUpTest'];
    }

    #[Test]
    public function the_index_names_each_declaration_s_tests_and_its_filter_reruns_only_them(): void
    {
        [$exit, $output] = $this->phpunit(true, []);
        $this->assertSame(0, $exit, $output);
        // The PHPT test, which has no class and method, runs first and indexes nothing.
        $this->assertStringContainsString('OK (6 tests', $output);
        $report = (string) file_get_contents($this->dir . '/coverage.json');
        $test = static fn(string $method, bool $dataProvider = false): array => ['class' => self::CLASS_NAME, 'method' => $method, 'data_provider' => $dataProvider];

        $this->assertSame([
            'truncated' => false,
            'workers_missing' => 0,
            'observations_without_test' => 0,
            'entries' => [
                ['endpoint' => 'GET /cats', 'status_key' => '200', 'content_type_key' => 'application/json', 'truncated' => false, 'tests' => [$test('test_cats')]],
                ['endpoint' => 'GET /pets', 'status_key' => '200', 'content_type_key' => 'application/json', 'truncated' => false, 'tests' => [$test('test_pet_allowed')]],
                ['endpoint' => 'GET /pets', 'status_key' => '403', 'content_type_key' => 'application/json', 'truncated' => false, 'tests' => [$test('test_pet_denied')]],
                ['endpoint' => 'GET /ranged', 'status_key' => '2XX', 'content_type_key' => 'application/json', 'truncated' => false, 'tests' => [$test('test_provided', true)]],
            ],
        ], json_decode($report, true, flags: JSON_THROW_ON_ERROR)['specs']['test-index']['test_index'] ?? null);
        foreach (['secret-data-set-name', 'secret-argument-value', 'with data set', '#0'] as $leak) {
            $this->assertStringNotContainsString($leak, $report);
        }

        // The documented rerun: one anchored alternation, data sets included.
        $filter = '^(' . implode('|', array_map(
            static fn(string $method): string => preg_quote(self::CLASS_NAME . '::' . $method, '/'),
            ['test_pet_denied', 'test_provided'],
        )) . ')( with data set .*)?$';
        [$exit, $output] = $this->phpunit(true, ['--filter', $filter]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('OK (3 tests', $output);
        // A partial run leaves the full run's report alone.
        $this->assertSame($report, (string) file_get_contents($this->dir . '/coverage.json'));
    }

    /** `--run-test-id` matches the full id, so a data provider test needs `--filter`. */
    #[Test]
    public function run_test_id_finds_a_plain_test_but_not_a_data_provider_one(): void
    {
        [, $help] = $this->spawn([PHP_BINARY, 'vendor/bin/phpunit', '--help'], []);
        if (!str_contains($help, '--run-test-id')) {
            $this->markTestSkipped('This PHPUnit has no --run-test-id; --filter is the supported rerun.');
        }

        [$exit, $output] = $this->phpunit(true, ['--run-test-id', self::CLASS_NAME . '::test_pet_denied']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('OK (1 test', $output);

        [, $output] = $this->phpunit(true, ['--run-test-id', self::CLASS_NAME . '::test_provided']);
        $this->assertStringContainsString('No tests executed', $output);
    }

    #[Test]
    public function a_worker_sidecar_carries_the_half_only_when_the_index_is_on(): void
    {
        foreach ([true, false] as $on) {
            [$exit, $output] = $this->phpunit($on, [], ['GESSO_SIDECAR_TOKEN' => $on ? 'on' : 'off']);
            $this->assertSame(0, $exit, $output);
            $sidecar = (string) file_get_contents((glob($this->dir . '/sidecars/*' . ($on ? 'on' : 'off') . '*.json') ?: [''])[0]);
            $this->assertSame($on, str_contains($sidecar, '"testIndex"'), $output);
            $this->assertStringNotContainsString('secret-', $sidecar);
        }

        [$exit, $output] = $this->phpunit(false, []);
        $this->assertSame(0, $exit, $output);
        $this->assertArrayNotHasKey('test_index', json_decode((string) file_get_contents($this->dir . '/coverage.json'), true, flags: JSON_THROW_ON_ERROR)['specs']['test-index']);
    }

    /** Issue #1107: each test runs in a child process, and the index is the one of an ordinary run. */
    #[Test]
    public function process_isolation_does_not_change_the_index(): void
    {
        $this->requireChildProcessExtensions();
        [$exit, $output] = $this->phpunit(true, []);
        $this->assertSame(0, $exit, $output);
        $ordinary = $this->index();
        $this->assertNotSame([], $ordinary['entries']);

        unlink($this->dir . '/coverage.json');
        [$exit, $output] = $this->phpunit(true, ['--process-isolation']);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($ordinary, $this->index());
    }

    /** Issue #1107, in one process and through a worker sidecar and `coverage:merge`. */
    #[Test]
    public function a_test_in_its_own_process_is_indexed_next_to_an_ordinary_one(): void
    {
        $this->requireChildProcessExtensions();
        $class = 'Studio\Gesso\Tests\Integration\Fixture\TestIndex\IsolatedTest';
        $expected = [
            'GET /cats' => [['class' => $class, 'method' => 'test_isolated_with_data', 'data_provider' => true]],
            'GET /pets' => [
                ['class' => $class, 'method' => 'test_isolated', 'data_provider' => false],
                ['class' => $class, 'method' => 'test_ordinary', 'data_provider' => false],
            ],
        ];

        [$exit, $output] = $this->phpunit(true, [], files: ['IsolatedTest.php']);
        $this->assertSame(0, $exit, $output);
        $index = $this->index();
        $this->assertSame($expected, array_column($index['entries'], 'tests', 'endpoint'));
        $this->assertSame(0, $index['observations_without_test']);
        $this->assertStringNotContainsString('secret-', (string) file_get_contents($this->dir . '/coverage.json'));

        unlink($this->dir . '/coverage.json');
        [$exit, $output] = $this->phpunit(true, [], ['GESSO_SIDECAR_TOKEN' => 'a'], ['IsolatedTest.php']);
        $this->assertSame(0, $exit, $output);
        [$exit, $output] = $this->spawn([
            PHP_BINARY, 'bin/gesso', 'coverage:merge',
            '--sidecar-dir=' . $this->dir . '/sidecars',
            '--spec-base-path=' . $this->repoRoot . '/tests/fixtures/specs',
            '--spec-name=test-index',
            '--report=json:' . $this->dir . '/coverage.json',
        ], []);
        $this->assertSame(0, $exit, $output);
        $this->assertSame($expected, array_column($this->index()['entries'], 'tests', 'endpoint'));
    }

    /** PHPUnit emits no Finished event for a test whose setUp() did not complete. */
    #[Test]
    #[DataProvider('provideA_test_aborted_in_set_up_leaves_no_context_behindCases')]
    public function a_test_aborted_in_set_up_leaves_no_context_behind(string $fixture): void
    {
        [, $output] = $this->phpunit(true, [], files: [$fixture . '.php']);
        $index = json_decode((string) file_get_contents($this->dir . '/coverage.json'), true, flags: JSON_THROW_ON_ERROR)['specs']['test-index']['test_index'] ?? null;

        $this->assertIsArray($index, $output);
        // tearDownAfterClass() validated GET /cats after the aborted test.
        $this->assertSame(1, $index['observations_without_test'], $output);
        $this->assertSame(['GET /pets'], array_column($index['entries'], 'endpoint'), $output);
    }

    /** @return array{entries: list<array<string, mixed>>, observations_without_test: int} */
    private function index(): array
    {
        return json_decode((string) file_get_contents($this->dir . '/coverage.json'), true, flags: JSON_THROW_ON_ERROR)['specs']['test-index']['test_index'];
    }

    private function requireChildProcessExtensions(): void
    {
        if (!interface_exists(ChildProcessExtension::class)) {
            $this->markTestSkipped('Before PHPUnit 13.4 no extension runs in a child process, so its tests are not indexed.');
        }
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @param list<string> $files fixture files, in run order
     *
     * @return array{int, string} exit code, stdout + stderr
     */
    private function phpunit(bool $testIndex, array $arguments, array $env = [], array $files = ['plain.phpt', 'TraceTest.php']): array
    {
        file_put_contents($this->dir . '/gesso.php', '<?php return ' . var_export([
            'spec' => ['base_path' => $this->repoRoot . '/tests/fixtures/specs', 'names' => ['test-index'], 'default' => 'test-index'],
            'coverage' => ['sidecar_dir' => 'sidecars', 'report_output' => ['json' => 'coverage.json'], 'test_index' => $testIndex],
        ], true) . ';');
        $fixtures = implode('', array_map(
            fn(string $file): string => '<file>' . $this->repoRoot . '/tests/Integration/Fixture/TestIndex/' . $file . '</file>',
            $files,
        ));
        file_put_contents($this->dir . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<phpunit bootstrap="%s/vendor/autoload.php" cacheDirectory="%s/.phpunit.cache" colors="false">'
            . '<testsuites><testsuite name="fixture">%s</testsuite></testsuites>'
            . '<extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="config" value="%s/gesso.php"/></bootstrap></extensions></phpunit>',
            $this->repoRoot,
            $this->dir,
            $fixtures,
            $this->dir,
        ));

        return $this->spawn([PHP_BINARY, 'vendor/bin/phpunit', '-c', $this->dir . '/phpunit.xml', ...$arguments], $env);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     *
     * @return array{int, string} exit code, stdout + stderr
     */
    private function spawn(array $command, array $env): array
    {
        $inherited = getenv();
        unset(
            $inherited['TEST_TOKEN'],
            $inherited['GESSO_SIDECAR_TOKEN'],
            $inherited['GESSO_RUN_ID'],
            $inherited['GITHUB_STEP_SUMMARY'],
        );
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repoRoot,
            [...$inherited, ...$env],
        );
        if (!is_resource($process)) {
            $this->fail('Could not spawn PHPUnit');
        }
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
