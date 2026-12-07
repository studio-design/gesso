<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const PHP_BINARY;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline\CaughtViolationTest;
use Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline\IsolatedTest;

use function array_map;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function implode;
use function is_dir;
use function is_resource;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sprintf;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

/**
 * Issue #858 end to end: violation-baseline hits recorded inside tests that
 * back up static properties still count, and tests in a separate process —
 * where the baseline is not applied — skip stale evaluation and refuse
 * generation instead of reporting live debt as removable.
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

        file_put_contents($this->dir . '/gesso.php', '<?php return ' . var_export([
            'spec' => ['base_path' => $this->repoRoot . '/tests/fixtures/specs', 'names' => ['psr7'], 'default' => 'psr7'],
            'coverage' => ['sidecar_dir' => 'sidecars'],
            'baseline' => ['violations' => 'baseline.json'],
            'baseline_stale' => ['violations' => 'fail'],
        ], true) . ';');
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dir . '/sidecars/*') ?: []), ...(glob($this->dir . '/*.*') ?: [])] as $path) {
            @unlink($path);
        }
        foreach (glob($this->dir . '/.phpunit.cache/*') ?: [] as $path) {
            @unlink($path);
        }
        foreach ([$this->dir . '/.phpunit.cache', $this->dir . '/sidecars', $this->dir] as $path) {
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

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(self::STALE_SKIPPED_FOR_ISOLATION, $output);
        $this->assertStringNotContainsString('can be removed', $output);
    }

    /** {@see CaughtViolationTest} is isolated only by the configuration. */
    #[Test]
    public function suite_wide_process_isolation_skips_stale_evaluation(): void
    {
        $this->commitBaseline();
        $this->configure(['CaughtViolationTest'], processIsolation: true);

        [$exit, $output] = $this->phpunit([]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(self::STALE_SKIPPED_FOR_ISOLATION, $output);
        $this->assertStringNotContainsString('can be removed', $output);
    }

    #[Test]
    public function the_merge_skips_stale_evaluation_for_a_worker_with_an_isolated_test(): void
    {
        $this->commitBaseline();
        $this->configure(['IsolatedTest']);

        [$exit, $output] = $this->phpunit(['GESSO_SIDECAR_TOKEN' => 'a']);
        $this->assertSame(0, $exit, $output);
        [$exit, $stderr] = $this->merge();

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('1 child process(es) ran', $stderr);
        $this->assertStringNotContainsString('can be removed', $stderr);
    }

    #[Test]
    public function generation_with_an_isolated_test_keeps_the_committed_baseline(): void
    {
        $this->commitBaseline();
        $committed = (string) file_get_contents($this->dir . '/baseline.json');
        $this->configure(['IsolatedTest']);

        [$exit, $output] = $this->phpunit(['GESSO_BASELINE_GENERATE' => '1']);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('[Gesso] WARNING: baseline generation refused because 1 child process(es) ran', $output);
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

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] FATAL: baseline generation refused because 1 of 1 worker sidecar(s) ran process-isolated tests (1 child process(es) ran', $stderr);
        $this->assertSame($committed, (string) file_get_contents($this->dir . '/baseline.json'));
    }

    /**
     * The baseline both shard fixtures generate in a plain run — the two
     * violations every fixture here repeats — plus an entry nothing produces.
     */
    private function commitBaseline(): void
    {
        $this->configure(['ShardATest', 'ShardBTest']);
        [$exit, $output] = $this->phpunit(['GESSO_BASELINE_GENERATE' => '1']);
        $this->assertSame(0, $exit, $output);
        $baseline = ViolationBaselineFile::read($this->dir . '/baseline.json');
        $this->assertSame(2, $baseline->count(), $output);
        $baseline->add($this->goneEntry());
        ViolationBaselineFile::write($this->dir . '/baseline.json', $baseline);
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
    private function configure(array $fixtures, bool $processIsolation = false): void
    {
        file_put_contents($this->dir . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<phpunit bootstrap="%s/vendor/autoload.php" cacheDirectory="%s/.phpunit.cache" colors="false" processIsolation="%s">'
            . '<testsuites><testsuite name="fixtures">%s</testsuite></testsuites>'
            . '<extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="config" value="%s/gesso.php"/>'
            . '</bootstrap></extensions></phpunit>',
            $this->repoRoot,
            $this->dir,
            $processIsolation ? 'true' : 'false',
            implode('', array_map(fn(string $fixture): string => "<file>{$this->fixtures}/{$fixture}.php</file>", $fixtures)),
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
