<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Extension\ChildProcessExtension;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline\CaughtViolationTest;
use Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline\IsolatedTest;
use Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline\IsolatedUncaughtTest;

use function array_filter;
use function array_map;
use function count;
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
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sprintf;
use function str_contains;
use function stream_get_contents;
use function strlen;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

/**
 * Issue #858 end to end: violation-baseline hits recorded inside tests that
 * back up static properties still count, and tests in a separate process —
 * where the baseline is not applied — skip stale evaluation and refuse
 * generation instead of reporting live debt as removable.
 *
 * Issue #865: on PHPUnit 13.4+ the extension runs in the child process and
 * reports back, so the baseline and coverage hold there; a child that does
 * not report (a PHPT test, or any child before 13.4) keeps the #858 fallback.
 */
final class ViolationBaselineIsolationIntegrationTest extends TestCase
{
    private const string STALE_SKIPPED_FOR_ISOLATION = 'NOTE: stale evaluation is skipped because 1 child process(es) ran';
    private string $repoRoot = '';
    private string $dir = '';
    private string $fixtures = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = realpath(__DIR__ . '/../..') ?: __DIR__ . '/../..';
        $this->dir = sys_get_temp_dir() . '/gesso-violation-isolation-' . uniqid('', true);
        mkdir($this->dir . '/sidecars', 0o755, recursive: true);
        $this->fixtures = $this->repoRoot . '/tests/Integration/Fixture/ViolationBaseline';

        $this->writeGessoConfig([
            'baseline' => ['violations' => 'baseline.json'],
            'baseline_stale' => ['violations' => 'fail'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dir . '/sidecars/*') ?: []), ...(glob($this->dir . '/*.*') ?: [])] as $path) {
            @unlink($path);
        }
        foreach ([...(glob($this->dir . '/.phpunit.cache/*') ?: []), ...(glob($this->dir . '/tmp/*') ?: [])] as $path) {
            @unlink($path);
        }
        foreach ([$this->dir . '/.phpunit.cache', $this->dir . '/sidecars', $this->dir . '/tmp', $this->dir] as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }
        parent::tearDown();
    }

    #[Test]
    public function hits_inside_tests_that_back_up_static_properties_are_counted(): void
    {
        $this->commitBaseline();
        $this->configure(['BackupStaticTest']);

        [$exit, $output] = $this->phpunit([]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('[Gesso] baseline: 3 entries, 2 hit, 1 stale (removable).', $output);
        $this->assertStringContainsString("can be removed from the baseline file:\n  - " . $this->goneEntry()->describe() . "\n", $output);
    }

    #[Test]
    public function a_worker_stages_hits_recorded_inside_tests_that_back_up_static_properties(): void
    {
        $this->commitBaseline();
        $this->configure(['BackupStaticTest']);

        [$exit, $output] = $this->phpunit(['GESSO_SIDECAR_TOKEN' => 'a']);
        $this->assertSame(0, $exit, $output);
        [$exit, $stderr] = $this->merge();

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] baseline: 3 entries, 2 hit, 1 stale (removable).', $stderr);
    }

    #[Test]
    public function generation_keeps_violations_recorded_inside_tests_that_back_up_static_properties(): void
    {
        $this->configure(['BackupStaticTest']);

        [$exit, $output] = $this->phpunit(['GESSO_BASELINE_GENERATE' => '1']);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(2, ViolationBaselineFile::read($this->dir . '/baseline.json')->count(), $output);
    }

    /** {@see IsolatedTest} opts in with `#[RunInSeparateProcess]`. */
    #[Test]
    public function a_method_isolated_test_skips_stale_evaluation(): void
    {
        $this->commitBaseline();
        $this->configure(['IsolatedTest']);

        [$exit, $output] = $this->phpunit([]);

        $this->assertIsolatedRunEvaluatesStaleness($exit, $output);
    }

    /** {@see CaughtViolationTest} is isolated only by the configuration. */
    #[Test]
    public function suite_wide_process_isolation_skips_stale_evaluation(): void
    {
        $this->commitBaseline();
        $this->configure(['CaughtViolationTest'], processIsolation: true);

        [$exit, $output] = $this->phpunit([]);

        $this->assertIsolatedRunEvaluatesStaleness($exit, $output);
    }

    #[Test]
    public function the_merge_skips_stale_evaluation_for_a_worker_with_an_isolated_test(): void
    {
        $this->commitBaseline();
        $this->configure(['IsolatedTest']);

        [$exit, $output] = $this->phpunit(['GESSO_SIDECAR_TOKEN' => 'a']);
        $this->assertSame(0, $exit, $output);
        // The child reports to the worker, never to the merge directly.
        $this->assertCount(1, glob($this->dir . '/sidecars/part-*') ?: []);
        [$exit, $stderr] = $this->merge();

        $this->assertIsolatedRunEvaluatesStaleness($exit, $stderr, mergeOutput: true);
    }

    #[Test]
    public function generation_with_an_isolated_test_keeps_the_committed_baseline(): void
    {
        $this->commitBaseline();
        $committed = (string) file_get_contents($this->dir . '/baseline.json');
        $this->configure(['IsolatedTest']);

        [$exit, $output] = $this->phpunit(['GESSO_BASELINE_GENERATE' => '1']);

        if (self::childProcessesReport()) {
            $this->assertSame(0, $exit, $output);
            $this->assertSame([$this->scalarBodyEntry()->key()], $this->baselineKeys(), $output);

            return;
        }
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('[Gesso] WARNING: [GSO416] baseline generation refused because 1 child process(es) ran', $output);
        $this->assertSame($committed, (string) file_get_contents($this->dir . '/baseline.json'));
    }

    /**
     * Issue #863: a worker's generation half holds only what its own process
     * saw, so the merge must refuse like the sequential run does.
     */
    #[Test]
    public function merged_generation_with_an_isolated_test_in_a_worker_keeps_the_committed_baseline(): void
    {
        $this->commitBaseline();
        $committed = (string) file_get_contents($this->dir . '/baseline.json');
        $this->configure(['IsolatedTest']);

        [$exit, $output] = $this->phpunit(['GESSO_SIDECAR_TOKEN' => 'a', 'GESSO_BASELINE_GENERATE' => '1']);
        $this->assertSame(0, $exit, $output);
        [$exit, $stderr] = $this->merge(['--baseline=violations=' . $this->dir . '/baseline.json']);

        if (self::childProcessesReport()) {
            $this->assertSame(0, $exit, $stderr);
            $this->assertSame([$this->scalarBodyEntry()->key()], $this->baselineKeys(), $stderr);

            return;
        }
        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO416] baseline generation refused because 1 of 1 worker sidecar(s) ran process-isolated tests (1 child process(es) ran', $stderr);
        $this->assertSame($committed, (string) file_get_contents($this->dir . '/baseline.json'));
    }

    /** Issue #865: a baselined violation that nothing catches. */
    #[Test]
    public function an_uncaught_baselined_violation_in_an_isolated_test_is_suppressed_and_hit(): void
    {
        $this->commitBaseline(withGoneEntry: false);
        $this->configure(['IsolatedUncaughtTest', 'ShardBTest']);

        [$exit, $output] = $this->phpunit([]);

        if (self::childProcessesReport()) {
            $this->assertSame(0, $exit, $output);
            $this->assertStringContainsString('[Gesso] baseline: 2 entries, 2 hit, 0 stale (removable).', $output);

            return;
        }
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('1) ' . IsolatedUncaughtTest::class . '::scalar_body_violates_the_contract', $output);
    }

    #[Test]
    public function an_isolated_violation_missing_from_the_baseline_still_fails(): void
    {
        ViolationBaselineFile::write($this->dir . '/baseline.json', new ViolationBaseline());
        $this->writeGessoConfig(['baseline' => ['violations' => 'baseline.json']]);
        $this->configure(['IsolatedUncaughtTest']);

        [$exit, $output] = $this->phpunit([]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('1) ' . IsolatedUncaughtTest::class . '::scalar_body_violates_the_contract', $output);
        if (self::childProcessesReport()) {
            $this->assertStringContainsString('[GSO212]', $output);
        }
    }

    /** Issue #865: coverage is folded in on a run without any baseline. */
    #[Test]
    public function an_endpoint_only_an_isolated_test_calls_is_covered(): void
    {
        $this->writeGessoConfig(['coverage' => ['sidecar_dir' => 'sidecars', 'report_output' => ['json' => 'coverage.json']]]);
        $this->configure(['IsolatedTest']);

        [$exit, $output] = $this->phpunit([]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(
            self::childProcessesReport() ? 1 : 0,
            $this->coveredEndpoints(),
            $output,
        );
    }

    /**
     * Issue #865: a child that never loads Gesso has nothing to hand back,
     * and must not read as a child that did not report.
     */
    #[Test]
    public function an_isolated_test_without_gesso_does_not_skip_stale_evaluation(): void
    {
        $this->commitBaseline();
        $this->configure(['ShardATest', 'ShardBTest', 'IsolatedWithoutGessoTest']);

        [$exit, $output] = $this->phpunit([]);

        if (self::childProcessesReport()) {
            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString('[Gesso] baseline: 3 entries, 2 hit, 1 stale (removable).', $output);

            return;
        }
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(self::STALE_SKIPPED_FOR_ISOLATION, $output);
    }

    /**
     * Issue #865: a child process's stderr errors its test, so the child's
     * diagnostics reach the parent, which prints each one-shot NOTE once.
     */
    #[Test]
    public function a_diagnostic_inside_an_isolated_test_is_printed_once_by_the_parent(): void
    {
        $this->writeGessoConfig([
            'spec' => ['base_path' => $this->repoRoot . '/tests/fixtures/specs', 'names' => ['composition'], 'default' => 'composition'],
            'strict' => ['required' => ['per_call' => 'warn']],
        ]);
        $this->configure(['IsolatedPerCallNoteTest']);

        [$exit, $output] = $this->phpunit([]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(
            self::childProcessesReport() ? 1 : 0,
            substr_count($output, '[OpenAPI Strict Required per-call] NOTE: POST /v1/pets/oneOf'),
            $output,
        );
    }

    /**
     * Issue #865: a child whose Gesso classes were all loaded before the
     * extension bootstrapped (here by the PHPUnit bootstrap file) still
     * applies the baseline.
     */
    #[Test]
    public function an_isolated_test_whose_gesso_classes_are_already_loaded_applies_the_baseline(): void
    {
        $this->commitBaseline(withGoneEntry: false);
        file_put_contents($this->dir . '/preload.php', sprintf(<<<'PHP'
            <?php
            require %s;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(%s)) as $file) {
                $relative = substr((string) $file, %d, -4);
                if (str_ends_with((string) $file, '.php') && preg_match('~^(Laravel|Symfony|Pest|Rector|PHPStan)/~', $relative) !== 1) {
                    class_exists('Studio\\Gesso\\' . str_replace('/', '\\', $relative));
                }
            }
            PHP, var_export($this->repoRoot . '/vendor/autoload.php', true), var_export($this->repoRoot . '/src', true), strlen($this->repoRoot . '/src/')));
        $this->configure(['IsolatedUncaughtTest', 'ShardBTest'], bootstrap: $this->dir . '/preload.php');

        [$exit, $output] = $this->phpunit([]);

        if (self::childProcessesReport()) {
            $this->assertSame(0, $exit, $output);
            $this->assertStringContainsString('[Gesso] baseline: 2 entries, 2 hit, 0 stale (removable).', $output);

            return;
        }
        $this->assertSame(1, $exit, $output);
    }

    /** A PHPT test's child process never bootstraps the extension. */
    #[Test]
    public function a_child_process_that_does_not_report_back_keeps_the_fallback(): void
    {
        $this->commitBaseline();
        $this->configure(['IsolatedTest', 'separate-process.phpt']);

        [$exit, $output] = $this->phpunit([]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(
            self::childProcessesReport()
                ? 'NOTE: stale evaluation is skipped because 1 of 2 child process(es) did not report back'
                : 'NOTE: stale evaluation is skipped because 2 child process(es) ran',
            $output,
        );
        $this->assertStringNotContainsString('can be removed', $output);
    }

    #[Test]
    public function child_processes_leave_no_temporary_directory_behind(): void
    {
        $this->commitBaseline();
        $this->configure(['IsolatedTest', 'CaughtViolationTest'], processIsolation: true);
        mkdir($this->dir . '/tmp');

        [$exit, $output] = $this->phpunit(['TMPDIR' => $this->dir . '/tmp']);

        $this->assertNotSame(255, $exit, $output);
        $this->assertSame([], glob($this->dir . '/tmp/gesso-child-*') ?: [], $output);
    }

    private static function childProcessesReport(): bool
    {
        return interface_exists(ChildProcessExtension::class);
    }

    /**
     * {@see IsolatedTest} meets only the scalar-body entry, so the other two
     * are stale — once the child reports its hit.
     */
    private function assertIsolatedRunEvaluatesStaleness(int $exit, string $output, bool $mergeOutput = false): void
    {
        if (self::childProcessesReport()) {
            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString('[Gesso] baseline: 3 entries, 1 hit, 2 stale (removable).', $output);

            return;
        }
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString($mergeOutput ? '1 child process(es) ran' : self::STALE_SKIPPED_FOR_ISOLATION, $output);
        $this->assertStringNotContainsString('can be removed', $output);
    }

    private function coveredEndpoints(): int
    {
        /** @var array{specs: array<string, array{endpoints: list<array{endpoint_state: string}>}>} $report */
        $report = json_decode((string) file_get_contents($this->dir . '/coverage.json'), true, flags: JSON_THROW_ON_ERROR);

        return count(array_filter(
            $report['specs']['psr7']['endpoints'],
            static fn(array $endpoint): bool => $endpoint['endpoint_state'] !== 'uncovered',
        ));
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function writeGessoConfig(array $settings): void
    {
        file_put_contents($this->dir . '/gesso.php', '<?php return ' . var_export([
            'spec' => ['base_path' => $this->repoRoot . '/tests/fixtures/specs', 'names' => ['psr7'], 'default' => 'psr7'],
            'coverage' => ['sidecar_dir' => 'sidecars'],
            ...$settings,
        ], true) . ';');
    }

    /**
     * The baseline both shard fixtures generate in a plain run — the two
     * violations every fixture here repeats — plus an entry nothing produces.
     */
    private function commitBaseline(bool $withGoneEntry = true): void
    {
        $this->configure(['ShardATest', 'ShardBTest']);
        [$exit, $output] = $this->phpunit(['GESSO_BASELINE_GENERATE' => '1']);
        $this->assertSame(0, $exit, $output);
        $baseline = ViolationBaselineFile::read($this->dir . '/baseline.json');
        $this->assertSame(2, $baseline->count(), $output);
        if ($withGoneEntry) {
            $baseline->add($this->goneEntry());
        }
        ViolationBaselineFile::write($this->dir . '/baseline.json', $baseline);
    }

    /** @return list<string> */
    private function baselineKeys(): array
    {
        return array_map(
            static fn(ViolationFingerprint $fingerprint): string => $fingerprint->key(),
            ViolationBaselineFile::read($this->dir . '/baseline.json')->sorted(),
        );
    }

    private function scalarBodyEntry(): ViolationFingerprint
    {
        return new ViolationFingerprint('psr7', 'GET', '/body/scalar', '200', 'application/json', 'response.body', '', 'type');
    }

    private function goneEntry(): ViolationFingerprint
    {
        return new ViolationFingerprint('psr7', 'GET', '/body/empty', '204', null, 'response.body', null, 'type');
    }

    /**
     * Write a phpunit.xml whose only test suite is the given fixture classes,
     * so the run is not partial.
     *
     * @param list<string> $fixtures
     */
    private function configure(array $fixtures, bool $processIsolation = false, ?string $bootstrap = null): void
    {
        file_put_contents($this->dir . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<phpunit bootstrap="%s" cacheDirectory="%s/.phpunit.cache" colors="false" processIsolation="%s">'
            . '<testsuites><testsuite name="fixtures">%s</testsuite></testsuites>'
            . '<extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="config" value="%s/gesso.php"/>'
            . '</bootstrap></extensions></phpunit>',
            $bootstrap ?? $this->repoRoot . '/vendor/autoload.php',
            $this->dir,
            $processIsolation ? 'true' : 'false',
            implode('', array_map(
                fn(string $fixture): string => sprintf('<file>%s/%s%s</file>', $this->fixtures, $fixture, str_contains($fixture, '.') ? '' : '.php'),
                $fixtures,
            )),
            $this->dir,
        ));
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{int, string}
     */
    private function phpunit(array $env): array
    {
        return $this->runCommand($env, ['vendor/bin/phpunit', '-c', $this->dir . '/phpunit.xml']);
    }

    /**
     * @param list<string> $options
     *
     * @return array{int, string}
     */
    private function merge(array $options = []): array
    {
        return $this->runCommand([], [
            'bin/gesso',
            'coverage:merge',
            '--config=' . $this->dir . '/gesso.php',
            '--expect-sidecars=1',
            ...$options,
        ]);
    }

    /**
     * Run a repository command with a controlled worker environment.
     *
     * @param array<string, string> $env
     * @param list<string> $command
     *
     * @return array{int, string} exit code, stdout + stderr
     */
    private function runCommand(array $env, array $command): array
    {
        $inherited = getenv();
        unset(
            $inherited['TEST_TOKEN'],
            $inherited['GESSO_SIDECAR_TOKEN'],
            $inherited['GESSO_RUN_ID'],
            $inherited['GESSO_BASELINE_GENERATE'],
            $inherited['OPENAPI_BASELINE_GENERATE'],
            $inherited['GITHUB_STEP_SUMMARY'],
        );
        $process = proc_open([PHP_BINARY, ...$command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoRoot, [...$inherited, ...$env]);
        if (!is_resource($process)) {
            $this->fail('Could not spawn ' . $command[0]);
        }
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        return [proc_close($process), $output];
    }
}
