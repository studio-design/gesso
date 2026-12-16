<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Tests\Integration\Fixture\DeprecationStaticBackup\NoticeInEachTest;

use function dirname;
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
use function rmdir;
use function sprintf;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

/**
 * PHPUnit's static backup puts static properties back after each test. The
 * deprecation counts must survive it, or the end-of-run line and the sidecar
 * read "nothing left to migrate" when that is false (issue #875).
 * {@see NoticeInEachTest} runs as a subprocess, as the setting is per run.
 */
final class DeprecationStaticBackupTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/gesso-deprecation-static-backup-' . uniqid('', true);
        mkdir($this->dir . '/sidecars', 0o755, recursive: true);
        file_put_contents($this->dir . '/gesso.php', '<?php return ' . var_export([
            'spec' => ['base_path' => dirname(__DIR__) . '/fixtures/specs', 'names' => ['petstore-3.0'], 'default' => 'petstore-3.0'],
            'coverage' => ['sidecar_dir' => 'sidecars'],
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

    #[Test]
    public function the_end_of_run_line_counts_every_test(): void
    {
        [$exit, $output] = $this->phpunit(extension: true);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('2 deprecated surface(s) still in use, 2 call(s): fixture.first (1), fixture.second (1).', $output);
    }

    #[Test]
    public function the_sidecar_counts_every_test(): void
    {
        [$exit, $output] = $this->phpunit(extension: true, env: ['GESSO_SIDECAR_TOKEN' => 'a']);

        $this->assertSame(0, $exit, $output);
        $sidecars = glob($this->dir . '/sidecars/*.json') ?: [];
        $this->assertCount(1, $sidecars, $output);
        $envelope = json_decode((string) file_get_contents($sidecars[0]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            'fixture.first' => ['count' => 1, 'removed_in' => '3.0'],
            'fixture.second' => ['count' => 1, 'removed_in' => '3.0'],
        ], $envelope['deprecations']['deprecations']);
    }

    #[Test]
    public function counts_survive_when_the_class_is_first_loaded_inside_a_test(): void
    {
        // Without the extension nothing loads the class before the first test.
        [$exit, $output] = $this->phpunit(extension: false);

        $this->assertSame(0, $exit, $output);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{int, string} exit code, stdout + stderr
     */
    private function phpunit(bool $extension, array $env = []): array
    {
        $root = dirname(__DIR__, 2);
        file_put_contents($this->dir . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<phpunit bootstrap="%1$s/vendor/autoload.php" cacheDirectory="%2$s/.phpunit.cache" colors="false" backupStaticProperties="true">'
            . '<testsuites><testsuite name="fixture"><file>%1$s/tests/Integration/Fixture/DeprecationStaticBackup/NoticeInEachTest.php</file></testsuite></testsuites>'
            . '%3$s</phpunit>',
            $root,
            $this->dir,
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
            $root,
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
