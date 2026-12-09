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
use Studio\Gesso\Tests\Integration\Fixture\TrackerStaticBackup\RecordingTest;

use function array_column;
use function array_filter;
use function array_keys;
use function array_values;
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
 * Today the restore after each test puts a serialized copy of the snapshot
 * back into the slots: the subscriber's pinned tracker keeps only what the
 * first test recorded, and the deprecation counts end empty. Named fix F2
 * (item B6, #864) keeps both; the assertions marked F2 flip with it.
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
            'coverage' => ['sidecar_dir' => 'sidecars', 'report_output' => ['json' => 'coverage.json']],
        ], true) . ';');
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

    /** @return iterable<string, array{bool, string, array<string, mixed>}> */
    public static function provideThe_state_seen_by_the_next_testCases(): iterable
    {
        // F2: the extension's slot holds an empty copy after the first test.
        yield 'extension, first loaded in the test' => [true, 'first-load', [
            'tracker loaded before the first test' => true,
            'deprecations loaded before the first test' => false,
            'covered seen by the next test' => [],
            'deprecations seen by the next test' => [],
        ]];
        yield 'extension, already loaded' => [true, 'already-loaded', [
            'tracker loaded before the first test' => true,
            'deprecations loaded before the first test' => true,
            'covered seen by the next test' => [],
            'deprecations seen by the next test' => [],
        ]];
        // A class first loaded in the test keeps its `null`-default tracker
        // slot but has its `[]`-default deprecation arrays reset; F2 keeps
        // `fixture.first` as well.
        yield 'no extension, first loaded in the test' => [false, 'first-load', [
            'tracker loaded before the first test' => false,
            'deprecations loaded before the first test' => false,
            'covered seen by the next test' => ['GET /body/null'],
            'deprecations seen by the next test' => [],
        ]];
        yield 'no extension, already loaded' => [false, 'already-loaded', [
            'tracker loaded before the first test' => true,
            'deprecations loaded before the first test' => true,
            'covered seen by the next test' => [],
            'deprecations seen by the next test' => [],
        ]];
    }

    /** @return iterable<string, array{string}> */
    public static function provideLoadCases(): iterable
    {
        yield 'first loaded in the test' => ['first-load'];
        yield 'already loaded' => ['already-loaded'];
    }

    /** @param array<string, mixed> $expected */
    #[Test]
    #[DataProvider('provideThe_state_seen_by_the_next_testCases')]
    public function the_state_seen_by_the_next_test(bool $extension, string $load, array $expected): void
    {
        [$exit, $output] = $this->phpunit($extension, $load, []);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($expected, json_decode((string) file_get_contents($this->dir . '/state.json'), true, flags: JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[DataProvider('provideLoadCases')]
    public function the_final_report_keeps_only_the_first_test(string $load): void
    {
        [$exit, $output] = $this->phpunit(true, $load, []);

        $this->assertSame(0, $exit, $output);
        $report = json_decode((string) file_get_contents($this->dir . '/coverage.json'), true, flags: JSON_THROW_ON_ERROR);
        $covered = array_values(array_filter(
            $report['specs']['psr7']['endpoints'],
            static fn(array $endpoint): bool => $endpoint['endpoint_state'] !== 'uncovered',
        ));
        // F2: `GET /body/scalar`, recorded by the second test, is lost.
        $this->assertSame(['GET /body/null'], array_column($covered, 'endpoint'), $output);
        // F2: both deprecation ids are lost, so no end-of-run line is printed.
        // Each notice also carries the prefix (a printer such as Collision shows it), so match the summary itself.
        $this->assertStringNotContainsString('deprecated surface(s) still in use', $output);
    }

    #[Test]
    #[DataProvider('provideLoadCases')]
    public function the_sidecar_keeps_only_the_first_test(string $load): void
    {
        [$exit, $output] = $this->phpunit(true, $load, ['GESSO_SIDECAR_TOKEN' => 'a']);

        $this->assertSame(0, $exit, $output);
        $sidecars = glob($this->dir . '/sidecars/*.json') ?: [];
        $this->assertCount(1, $sidecars, $output);
        $envelope = json_decode((string) file_get_contents($sidecars[0]), true, flags: JSON_THROW_ON_ERROR);
        // F2: the coverage half lacks `GET /body/scalar`.
        $this->assertSame(['GET /body/null'], array_keys($envelope['coverage']['specs']['psr7']));
        // F2: the deprecations half is empty.
        $this->assertSame([], $envelope['deprecations']['deprecations']);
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
            [PHP_BINARY, 'vendor/bin/phpunit', '-c', $this->dir . '/phpunit.xml'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repoRoot,
            [...$inherited, 'GESSO_TRACKER_CASE_DIR' => $this->dir, 'GESSO_TRACKER_CASE_LOAD' => $load, ...$env],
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
