<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\Tests\Integration\Fixture\TrackerStaticBackup\RecordingTest;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function is_dir;
use function is_resource;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sprintf;
use function stream_get_contents;
use function sys_get_temp_dir;
use function trim;
use function uniqid;
use function unlink;
use function var_export;

/**
 * Characterization (issue #904, item A1 of the 2026-12-07 v3 design note):
 * what {@see OpenApiCoverageTracker} and {@see Deprecations} keep when two
 * consecutive tests under PHPUnit's static backup each record a different
 * path and deprecation id. {@see RecordingTest} runs as a subprocess, with
 * and without the extension, with both classes first loaded inside the
 * first test or already loaded by the bootstrap.
 *
 * The slots live in {@see RunState}, which static backup cannot copy, so
 * both tests' observations and deprecation counts reach the report and the
 * sidecar in every case (named fix F2, issue #864). Before it, the restore
 * put a serialized copy back into the slots: the report kept only the first
 * test and the deprecation counts ended empty.
 */
final class CoverageTrackerStaticBackupTest extends TestCase
{
    private string $repoRoot = '';
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = realpath(__DIR__ . '/../..') ?: __DIR__ . '/../..';
        $this->dir = sys_get_temp_dir() . '/gesso-tracker-static-backup-' . uniqid('', true);
        mkdir($this->dir . '/sidecars', 0o755, recursive: true);
        file_put_contents($this->dir . '/gesso.php', '<?php return ' . var_export([
            'spec' => ['base_path' => $this->repoRoot . '/tests/fixtures/specs', 'names' => ['psr7'], 'default' => 'psr7'],
            // test_index on: the extension installs that tracker only when it records.
            'coverage' => ['sidecar_dir' => 'sidecars', 'report_output' => ['json' => 'coverage.json'], 'test_index' => true, 'traffic_dir' => 'traffic'],
        ], true) . ';');
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dir . '/sidecars/*') ?: []), ...(glob($this->dir . '/traffic/*') ?: []), ...(glob($this->dir . '/.phpunit.cache/*') ?: []), ...(glob($this->dir . '/*.*') ?: [])] as $path) {
            @unlink($path);
        }
        foreach ([$this->dir . '/sidecars', $this->dir . '/traffic', $this->dir . '/.phpunit.cache', $this->dir] as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{bool, string, bool, bool}> */
    public static function provideThe_state_seen_by_the_next_testCases(): iterable
    {
        yield 'extension, first loaded in the test' => [true, 'first-load', true, false];
        yield 'extension, already loaded' => [true, 'already-loaded', true, true];
        yield 'no extension, first loaded in the test' => [false, 'first-load', false, false];
        yield 'no extension, already loaded' => [false, 'already-loaded', true, true];
    }

    /** @return iterable<string, array{string}> */
    public static function provideLoadCases(): iterable
    {
        yield 'first loaded in the test' => ['first-load'];
        yield 'already loaded' => ['already-loaded'];
    }

    #[Test]
    #[DataProvider('provideThe_state_seen_by_the_next_testCases')]
    public function the_state_seen_by_the_next_test(bool $extension, string $load, bool $trackerLoaded, bool $deprecationsLoaded): void
    {
        [$exit, $output] = $this->phpunit($extension, $load, []);

        $this->assertSame(0, $exit, $output);
        $this->assertSame([
            'tracker loaded before the first test' => $trackerLoaded,
            'deprecations loaded before the first test' => $deprecationsLoaded,
            'covered seen by the next test' => ['GET /body/null'],
            'deprecations seen by the next test' => ['fixture.first' => 1],
            'tracker slots kept' => [
                'coverage' => true,
                'strictRequired' => true,
                'strictAdditionalProperties' => true,
                'schemaBranches' => true,
                'sdkExercise' => true,
                'testIndex' => true,
            ],
        ], json_decode((string) file_get_contents($this->dir . '/state.json'), true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[DataProvider('provideLoadCases')]
    public function the_final_report_keeps_both_tests(string $load): void
    {
        [$exit, $output] = $this->phpunit(true, $load, []);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(['GET /body/null', 'GET /body/scalar'], $this->coveredEndpoints('coverage.json'), $output);
        // Each notice also carries the prefix (a printer such as Collision shows it), so match the summary itself.
        $this->assertStringContainsString('2 deprecated surface(s) still in use', $output);
    }

    /** Issue #779: the recorder lives in {@see RunState} too, so its file handle and dedup survive the restore. */
    #[Test]
    #[DataProvider('provideLoadCases')]
    public function the_traffic_file_keeps_both_tests(string $load): void
    {
        [$exit, $output] = $this->phpunit(true, $load, []);

        $this->assertSame(0, $exit, $output);
        $files = glob($this->dir . '/traffic/traffic-*.jsonl') ?: [];
        $this->assertCount(1, $files, $output);
        $paths = array_map(
            static fn(string $line): string => json_decode($line, true, flags: JSON_THROW_ON_ERROR)['path'],
            explode("\n", trim((string) file_get_contents($files[0]))),
        );
        $this->assertSame(['/body/null', '/body/scalar'], $paths);
    }

    #[Test]
    #[DataProvider('provideLoadCases')]
    public function the_sidecar_and_its_merge_keep_both_tests(string $load): void
    {
        [$exit, $output] = $this->phpunit(true, $load, ['GESSO_SIDECAR_TOKEN' => 'a']);

        $this->assertSame(0, $exit, $output);
        $sidecars = glob($this->dir . '/sidecars/*.json') ?: [];
        $this->assertCount(1, $sidecars, $output);
        $envelope = json_decode((string) file_get_contents($sidecars[0]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['GET /body/null', 'GET /body/scalar'], array_keys($envelope['coverage']['specs']['psr7']));
        $this->assertSame(['fixture.first', 'fixture.second'], array_keys($envelope['deprecations']['deprecations']));
        foreach (['strictRequired', 'strictAdditionalProperties', 'schemaBranches'] as $half) {
            $this->assertSame(['GET /body/null', 'GET /body/scalar'], array_keys($envelope[$half]['observations']['psr7']), $half);
        }
        $this->assertSame(['GET /body/null', 'GET /body/scalar'], array_keys($envelope['testIndex']['specs']['psr7']['responses']));

        [$mergeExit, $mergeOutput] = $this->spawn([
            PHP_BINARY,
            'bin/gesso',
            'coverage:merge',
            '--spec-base-path=' . $this->repoRoot . '/tests/fixtures/specs',
            '--spec-name=psr7',
            '--sidecar-dir=' . $this->dir . '/sidecars',
            '--report=json:' . $this->dir . '/merged.json',
        ], []);
        $this->assertSame(0, $mergeExit, $mergeOutput);
        $this->assertSame(['GET /body/null', 'GET /body/scalar'], $this->coveredEndpoints('merged.json'), $mergeOutput);
        $this->assertStringContainsString('2 deprecated surface(s) still in use', $mergeOutput);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{int, string} exit code, stdout + stderr
     */
    private function phpunit(bool $extension, string $load, array $env): array
    {
        $fixture = $this->repoRoot . '/tests/Integration/Fixture/TrackerStaticBackup';
        file_put_contents($this->dir . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<phpunit bootstrap="%s/bootstrap.php" cacheDirectory="%s/.phpunit.cache" colors="false">'
            . '<testsuites><testsuite name="fixture"><file>%s/RecordingTest.php</file></testsuite></testsuites>'
            . '%s</phpunit>',
            $fixture,
            $this->dir,
            $fixture,
            $extension
                ? '<extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
                    . '<parameter name="config" value="' . $this->dir . '/gesso.php"/></bootstrap></extensions>'
                : '',
        ));

        return $this->spawn([PHP_BINARY, 'vendor/bin/phpunit', '-c', $this->dir . '/phpunit.xml'], [
            'GESSO_TRACKER_CASE_DIR' => $this->dir,
            'GESSO_TRACKER_CASE_LOAD' => $load,
            ...$env,
        ]);
    }

    /** @return list<string> the endpoints a JSON coverage report in the case directory counts as covered */
    private function coveredEndpoints(string $file): array
    {
        $report = json_decode((string) file_get_contents($this->dir . '/' . $file), true, flags: JSON_THROW_ON_ERROR);

        return array_column(array_values(array_filter(
            $report['specs']['psr7']['endpoints'],
            static fn(array $endpoint): bool => $endpoint['endpoint_state'] !== 'uncovered',
        )), 'endpoint');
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
            $inherited['GESSO_BASELINE_GENERATE'],
            $inherited['OPENAPI_BASELINE_GENERATE'],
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
