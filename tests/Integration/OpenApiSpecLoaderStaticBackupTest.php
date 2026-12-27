<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const GLOB_ONLYDIR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Integration\Fixture\LoaderStaticBackup\LoaderStateTest;

use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function is_dir;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sprintf;
use function str_starts_with;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function version_compare;

/**
 * Characterization (issue #906, item A1 of the 2026-12-07 v3 design note):
 * what {@see OpenApiSpecLoader} holds in the test after the one that
 * configured it, under PHPUnit's static backup and without the extension.
 * {@see LoaderStateTest} runs as a subprocess, either with the loader class
 * first loaded inside the first test or already loaded and configured by the
 * bootstrap, and with no client, a serializable client or a client holding a
 * closure.
 *
 * Since named fix F5 (item B7 #896) every loader static defaults to `null`,
 * so a configuration made in the test that first loads the class is kept or
 * reset as a whole, loaded specs included. The installed
 * sebastian/global-state decides which, see {@see self::nullDefaultsAreReset()}. A
 * client holding a closure is left out of the snapshot, so it survives a
 * restore the rest of the configuration does not.
 */
final class OpenApiSpecLoaderStaticBackupTest extends TestCase
{
    private const array DEFAULTS = [
        'allowRemoteRefs' => false,
        'allowedRemoteRefHosts' => [],
        'maxRemoteRefBytes' => OpenApiSpecLoader::DEFAULT_MAX_REMOTE_REF_BYTES,
        'remoteSpecs' => [],
    ];
    private string $repoRoot = '';
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = realpath(__DIR__ . '/../..') ?: __DIR__ . '/../..';
        $this->dir = sys_get_temp_dir() . '/gesso-loader-static-backup-' . uniqid('', true);
        foreach (['bootstrap', 'test1'] as $label) {
            mkdir("{$this->dir}/{$label}", 0o755, recursive: true);
            file_put_contents("{$this->dir}/{$label}/svc.json", json_encode([
                'openapi' => '3.0.3',
                'info' => ['title' => $label, 'version' => '1'],
                'paths' => [],
            ], JSON_THROW_ON_ERROR));
        }
        $fixture = $this->repoRoot . '/tests/Integration/Fixture/LoaderStaticBackup';
        file_put_contents($this->dir . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<phpunit bootstrap="%s/bootstrap.php" cacheDirectory="%s/.phpunit.cache" colors="false">'
            . '<testsuites><testsuite name="fixture"><file>%s/LoaderStateTest.php</file></testsuite></testsuites>'
            . '</phpunit>',
            $fixture,
            $this->dir,
            $fixture,
        ));
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dir . '/*/*') ?: []), ...(glob($this->dir . '/.phpunit.cache/*') ?: []), ...(glob($this->dir . '/*.*') ?: [])] as $path) {
            @unlink($path);
        }
        foreach ([...(glob($this->dir . '/*', GLOB_ONLYDIR) ?: []), $this->dir . '/.phpunit.cache', $this->dir] as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function provideThe_loader_state_seen_by_the_next_testCases(): iterable
    {
        // F5 (#896): the prefixes and the loaded spec survive with the base path.
        yield 'first loaded in the test, no client' => ['first-load', 'none', [
            'loaded before the first test' => false,
            'configuration' => ['basePath' => 'test1', 'stripPrefixes' => ['/test1'], 'httpClient' => null, 'requestFactory' => null] + self::DEFAULTS,
            'strip prefixes' => ['/test1'],
            'load svc' => 'test1',
        ]];
        // F5 (#896): the client survives with the remote-ref opt-in it was configured with.
        yield 'first loaded in the test, serializable client' => ['first-load', 'serializable', [
            'loaded before the first test' => false,
            'configuration' => [
                'basePath' => 'test1',
                'stripPrefixes' => ['/test1'],
                'httpClient' => 'client test1',
                'requestFactory' => 'HttpFactory',
                'allowRemoteRefs' => true,
                'allowedRemoteRefHosts' => ['test1.test'],
            ] + self::DEFAULTS,
            'strip prefixes' => ['/test1'],
            'load svc' => 'test1',
        ]];
        yield 'first loaded in the test, client holding a closure' => ['first-load', 'closure', [
            'loaded before the first test' => false,
            'configuration' => [
                'basePath' => 'test1',
                'stripPrefixes' => ['/test1'],
                'httpClient' => 'client test1',
                'requestFactory' => 'HttpFactory',
                'allowRemoteRefs' => true,
                'allowedRemoteRefHosts' => ['test1.test'],
            ] + self::DEFAULTS,
            'strip prefixes' => ['/test1'],
            'load svc' => 'test1',
        ]];
        yield 'already loaded, no client' => ['already-loaded', 'none', [
            'loaded before the first test' => true,
            'configuration' => ['basePath' => 'bootstrap', 'stripPrefixes' => ['/bootstrap'], 'httpClient' => null, 'requestFactory' => null] + self::DEFAULTS,
            'strip prefixes' => ['/bootstrap'],
            'load svc' => 'bootstrap',
        ]];
        yield 'already loaded, serializable client' => ['already-loaded', 'serializable', [
            'loaded before the first test' => true,
            'configuration' => [
                'basePath' => 'bootstrap',
                'stripPrefixes' => ['/bootstrap'],
                'httpClient' => 'client bootstrap',
                'requestFactory' => 'HttpFactory',
                'allowRemoteRefs' => true,
                'allowedRemoteRefHosts' => ['bootstrap.test'],
            ] + self::DEFAULTS,
            'strip prefixes' => ['/bootstrap'],
            'load svc' => 'bootstrap',
        ]];
        // The unserializable client is the one value the restore does not reach.
        yield 'already loaded, client holding a closure' => ['already-loaded', 'closure', [
            'loaded before the first test' => true,
            'configuration' => [
                'basePath' => 'bootstrap',
                'stripPrefixes' => ['/bootstrap'],
                'httpClient' => 'client test1',
                'requestFactory' => 'HttpFactory',
                'allowRemoteRefs' => true,
                'allowedRemoteRefHosts' => ['bootstrap.test'],
            ] + self::DEFAULTS,
            'strip prefixes' => ['/bootstrap'],
            'load svc' => 'bootstrap',
        ]];
    }

    /** @param array<string, mixed> $expected */
    #[Test]
    #[DataProvider('provideThe_loader_state_seen_by_the_next_testCases')]
    public function the_loader_state_seen_by_the_next_test(string $load, string $client, array $expected): void
    {
        if ($load === 'first-load' && self::nullDefaultsAreReset()) {
            $expected = [
                'loaded before the first test' => false,
                'configuration' => null,
                'strip prefixes' => [],
                'load svc' => 'InvalidOpenApiSpecException',
            ];
        }
        $env = getenv();
        $env['GESSO_LOADER_CASE_DIR'] = $this->dir;
        $env['GESSO_LOADER_CASE_LOAD'] = $load;
        $env['GESSO_LOADER_CASE_CLIENT'] = $client;
        $process = proc_open(
            [PHP_BINARY, 'vendor/bin/phpunit', '-c', $this->dir . '/phpunit.xml'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repoRoot,
            $env,
        );
        if (!is_resource($process)) {
            $this->fail('Could not spawn PHPUnit');
        }
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $output);
        $this->assertSame($expected, json_decode((string) file_get_contents($this->dir . '/state.json'), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * For a class first loaded inside a test, sebastian/global-state reset only
     * the non-`null` defaults before 8.0.4 and 9.0.2, and resets all of them since.
     */
    private static function nullDefaultsAreReset(): bool
    {
        $version = (string) InstalledVersions::getVersion('sebastian/global-state');

        return version_compare($version, str_starts_with($version, '8.') ? '8.0.4' : '9.0.2', '>=');
    }
}
