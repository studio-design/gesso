<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\TextUI\Configuration\Configuration;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline\ShardATest;

use function escapeshellarg;
use function fclose;
use function file_exists;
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
use function str_contains;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

/**
 * Issue #740 end to end: two real PHPUnit shards enforce one violation
 * baseline and stage their hits, and the real `gesso coverage:merge` names
 * only the entry neither shard hit.
 */
final class ViolationBaselineMergeIntegrationTest extends TestCase
{
    private string $repoRoot = '';
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = realpath(__DIR__ . '/../..') ?: __DIR__ . '/../..';
        $this->dir = sys_get_temp_dir() . '/gesso-violation-merge-' . uniqid('', true);
        mkdir($this->dir . '/sidecars', 0o755, recursive: true);

        $fixtures = $this->repoRoot . '/tests/Integration/Fixture/ViolationBaseline';
        file_put_contents($this->dir . '/gesso.php', '<?php return ' . var_export([
            'spec' => ['base_path' => $this->repoRoot . '/tests/fixtures/specs', 'names' => ['psr7'], 'default' => 'psr7'],
            'coverage' => ['sidecar_dir' => 'sidecars'],
            'baseline' => ['violations' => 'baseline.json'],
            'baseline_stale' => ['violations' => 'fail'],
        ], true) . ';');
        file_put_contents($this->dir . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<phpunit bootstrap="%s/vendor/autoload.php" cacheDirectory="%s/.phpunit.cache" colors="false">'
            . '<testsuites><testsuite name="A"><file>%s/ShardATest.php</file></testsuite>'
            . '<testsuite name="B"><file>%s/ShardBTest.php</file></testsuite></testsuites>'
            . '<extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="config" value="%s/gesso.php"/>'
            . '</bootstrap></extensions></phpunit>',
            $this->repoRoot,
            $this->dir,
            $fixtures,
            $fixtures,
            $this->dir,
        ));

        // The committed baseline: what both shards produce, plus one entry
        // the code no longer produces.
        [$exit, $output] = $this->runCommand(['GESSO_BASELINE_GENERATE' => '1'], ['vendor/bin/phpunit', '-c', $this->dir . '/phpunit.xml']);
        $this->assertSame(0, $exit, $output);
        $baseline = ViolationBaselineFile::read($this->dir . '/baseline.json');
        $this->assertSame(2, $baseline->count(), $output);
        $baseline->add($this->goneEntry());
        ViolationBaselineFile::write($this->dir . '/baseline.json', $baseline);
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
    public function the_merge_names_only_the_entry_no_shard_hit(): void
    {
        $this->runShard('a', ['--testsuite', 'A']);
        $this->runShard('b', ['--testsuite', 'B']);

        [$exit, $stderr] = $this->merge();

        $this->assertSame(1, $exit, $stderr);
        $this->assertStringContainsString('[Gesso] baseline: 3 entries, 2 hit, 1 stale (removable).', $stderr);
        $this->assertStringContainsString("[Gesso] FATAL: 1 baseline entry(ies) no longer occurred and can be removed from the baseline file:\n  - " . $this->goneEntry()->describe() . "\n", $stderr);
        $this->assertStringContainsString('OpenAPI baseline stale entries', (string) file_get_contents($this->dir . '/summary.md'));
    }

    #[Test]
    public function a_shard_with_an_extra_filter_reports_no_removal_candidates(): void
    {
        $this->runShard('a', ['--testsuite', 'A', '--filter', 'scalar_body_violates_the_contract']);
        $this->runShard('b', ['--testsuite', 'B']);

        [$exit, $stderr] = $this->merge();

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('NOTE: stale evaluation is skipped because 1 of 2 worker(s) ran a partial selection (--filter)', $stderr);
        $this->assertStringNotContainsString('can be removed', $stderr);
        $this->assertFalse(
            file_exists($this->dir . '/summary.md') && str_contains((string) file_get_contents($this->dir . '/summary.md'), 'OpenAPI baseline stale entries'),
            'no removal candidates in the step summary either',
        );
    }

    #[Test]
    #[RequiresMethod(Configuration::class, 'hasTestFilesFile')]
    public function a_named_shard_selected_by_a_test_files_file_is_partial(): void
    {
        // PHPUnit 13's --test-files-file narrows a shard like a path
        // argument; only --testsuite is the documented sharding axis.
        file_put_contents($this->dir . '/files.txt', $this->repoRoot . "/tests/Integration/Fixture/ViolationBaseline/ShardATest.php\n");
        $this->runShard('a', ['--test-files-file', $this->dir . '/files.txt']);
        $this->runShard('b', ['--testsuite', 'B']);

        [$exit, $stderr] = $this->merge();

        $this->assertSame(0, $exit, $stderr);
        $this->assertStringContainsString('NOTE: stale evaluation is skipped because 1 of 2 worker(s) ran a partial selection (--test-files-file)', $stderr);
        $this->assertStringNotContainsString('can be removed', $stderr);
    }

    /** An entry neither {@see ShardATest} nor its sibling produces. */
    private function goneEntry(): ViolationFingerprint
    {
        return new ViolationFingerprint('psr7', 'GET', '/body/empty', '204', null, 'response.body', null, 'type');
    }

    /** @param list<string> $selection */
    private function runShard(string $token, array $selection): void
    {
        [$exit, $output] = $this->runCommand(
            ['GESSO_SIDECAR_TOKEN' => $token],
            ['vendor/bin/phpunit', '-c', $this->dir . '/phpunit.xml', ...$selection],
        );
        $this->assertSame(0, $exit, $output);
    }

    /** @return array{int, string} */
    private function merge(): array
    {
        return $this->runCommand([], [
            'bin/gesso',
            'coverage:merge',
            '--config=' . $this->dir . '/gesso.php',
            '--expect-sidecars=2',
            '--github-step-summary=' . $this->dir . '/summary.md',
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
        $quoted = [];
        foreach ($command as $part) {
            $quoted[] = escapeshellarg($part);
        }

        $process = proc_open(implode(' ', $quoted), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoRoot, [...$inherited, ...$env]);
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
