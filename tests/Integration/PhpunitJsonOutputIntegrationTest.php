<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Version;
use Studio\Gesso\Internal\AgentEnvironment;

use function array_map;
use function fclose;
use function file_put_contents;
use function getenv;
use function glob;
use function implode;
use function is_array;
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
use function version_compare;

/**
 * Issue #890: under `phpunit --json` (PHPUnit 13.5+) stdout must stay one
 * JSON document, so the console report goes to STDERR and a failing gate
 * ends the process only after PHPUnit has written its document.
 */
final class PhpunitJsonOutputIntegrationTest extends TestCase
{
    private const string REPORT = 'OpenAPI Contract Test Coverage';
    private const string GATE_LINE = '[OpenAPI Coverage] FAIL: [GSO402]';
    private const string LATER_GATE = '[OpenAPI Strict Additional Properties]';
    private const string PREMATURE_END = 'Premature end of PHP process';
    private string $repoRoot = '';
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = realpath(__DIR__ . '/../..') ?: __DIR__ . '/../..';
        $this->dir = sys_get_temp_dir() . '/gesso-phpunit-json-' . uniqid('', true);
        mkdir($this->dir, 0o755, recursive: true);
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dir . '/.phpunit.cache/*') ?: []), ...(glob($this->dir . '/*') ?: [])] as $path) {
            @unlink($path);
        }
        foreach ([$this->dir . '/.phpunit.cache', $this->dir] as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }
        parent::tearDown();
    }

    #[Test]
    public function a_passing_run_keeps_stdout_one_json_document(): void
    {
        $this->requireJsonOutput();
        $this->configure(['PassingTest'], gated: false);

        [$exit, $stdout, $stderr] = $this->phpunit(['--json']);

        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertSame(['status' => 'completed', 'shellExitCode' => 0], $this->outcome($stdout));
        $this->assertStringContainsString(self::REPORT, $stderr);
    }

    #[Test]
    public function a_failing_assertion_keeps_stdout_one_json_document(): void
    {
        $this->requireJsonOutput();
        $this->configure(['FailingAssertionTest'], gated: false);

        [$exit, $stdout, $stderr] = $this->phpunit(['--json']);

        $this->assertSame(1, $exit, $stdout . $stderr);
        $this->assertSame(['status' => 'completed', 'shellExitCode' => 1], $this->outcome($stdout));
    }

    #[Test]
    public function a_failing_gate_exits_one_after_the_json_document(): void
    {
        $this->requireJsonOutput();
        $this->configure(['PassingTest', 'UndocumentedPropertyTest'], gated: true);

        [$exit, $stdout, $stderr] = $this->phpunit(['--json']);

        $this->assertSame(1, $exit, $stdout . $stderr);
        // PHPUnit's own verdict: the gate failure exists only in the exit status.
        $this->assertSame(['status' => 'completed', 'shellExitCode' => 0], $this->outcome($stdout));
        $this->assertStringContainsString(self::GATE_LINE, $stderr);
        $this->assertStringNotContainsString(self::LATER_GATE, $stderr);
    }

    /**
     * Issue #931: outside JSON output the report stays on stdout, and a failing
     * gate exits 1 after PHPUnit has printed its result, so PHPUnit 13.5 does
     * not report a premature end with status 2.
     */
    #[Test]
    public function a_human_run_keeps_the_report_on_stdout_and_exits_one(): void
    {
        $this->configure(['PassingTest', 'UndocumentedPropertyTest'], gated: true);

        [$exit, $stdout, $stderr] = $this->phpunit([]);

        $this->assertSame(1, $exit, $stdout . $stderr);
        $this->assertStringContainsString(self::REPORT, $stdout);
        $this->assertStringContainsString('OK (2 tests', $stdout);
        $this->assertStringNotContainsString(self::PREMATURE_END, $stdout . $stderr);
        $this->assertStringContainsString(self::GATE_LINE, $stderr);
        $this->assertStringNotContainsString(self::LATER_GATE, $stdout . $stderr);
    }

    /**
     * Issue #931: a configuration error ends the run at bootstrap, before any
     * test. PHPUnit 13.5 reports that exit as a premature end with status 2,
     * and no extension API lets the run end there with another status.
     */
    #[Test]
    public function a_configuration_error_ends_the_run_at_bootstrap(): void
    {
        $this->configure(['PassingTest'], gated: false, config: ['coverage' => ['min_coverage' => ['endpoint' => 200]]]);

        [$exit, $stdout, $stderr] = $this->phpunit([]);

        $this->assertSame(version_compare(Version::id(), '13.5.0', '<') ? 1 : 2, $exit, $stdout . $stderr);
        $this->assertStringContainsString('[Gesso] FATAL: [GSO901]', $stderr);
        $this->assertStringNotContainsString('OK (', $stdout);
    }

    private function requireJsonOutput(): void
    {
        if (version_compare(Version::id(), '13.5.0', '<')) {
            $this->markTestSkipped('phpunit --json needs PHPUnit 13.5 or later.');
        }
    }

    /**
     * Decode stdout as exactly one JSON document and return its outcome.
     *
     * @return array{status: mixed, shellExitCode: mixed}
     */
    private function outcome(string $stdout): array
    {
        $document = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $outcome = is_array($document) && is_array($document['outcome'] ?? null) ? $document['outcome'] : [];

        return ['status' => $outcome['status'] ?? null, 'shellExitCode' => $outcome['shellExitCode'] ?? null];
    }

    /**
     * Gated runs fail the endpoint threshold, and would also report the
     * undocumented property if the run went on past that gate.
     *
     * @param list<string> $fixtures
     * @param array<string, mixed> $config merged over the spec configuration
     */
    private function configure(array $fixtures, bool $gated, array $config = []): void
    {
        $config += ['spec' => ['base_path' => $this->repoRoot . '/tests/fixtures/specs', 'names' => ['psr7'], 'default' => 'psr7']];
        if ($gated) {
            $config['coverage'] = ['min_coverage' => ['endpoint' => 100, 'strict' => true]];
            $config['strict'] = ['additional_properties' => ['run' => 'fail']];
        }
        file_put_contents($this->dir . '/gesso.php', '<?php return ' . var_export($config, true) . ';');
        file_put_contents($this->dir . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<phpunit bootstrap="%s/vendor/autoload.php" cacheDirectory="%s/.phpunit.cache" colors="false">'
            . '<testsuites><testsuite name="fixtures">%s</testsuite></testsuites>'
            . '<extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="config" value="%s/gesso.php"/>'
            . '</bootstrap></extensions></phpunit>',
            $this->repoRoot,
            $this->dir,
            implode('', array_map(fn(string $fixture): string => "<file>{$this->repoRoot}/tests/Integration/Fixture/JsonStdout/{$fixture}.php</file>", $fixtures)),
            $this->dir,
        ));
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function phpunit(array $arguments): array
    {
        $env = getenv();
        // Agent detection and PAO change the console mode; pin a human run.
        foreach (['GESSO_CONSOLE_OUTPUT', 'OPENAPI_CONSOLE_OUTPUT', 'PAO_FORCE', 'GITHUB_STEP_SUMMARY', 'TEST_TOKEN', 'GESSO_SIDECAR_TOKEN', 'GESSO_BASELINE_GENERATE', 'OPENAPI_BASELINE_GENERATE'] as $name) {
            unset($env[$name]);
        }
        foreach (AgentEnvironment::ENV_VARS as $name) {
            unset($env[$name]);
        }
        $process = proc_open(
            [PHP_BINARY, 'vendor/bin/phpunit', '-c', $this->dir . '/phpunit.xml', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repoRoot,
            $env,
        );
        if (!is_resource($process)) {
            $this->fail('Could not spawn phpunit');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        return [proc_close($process), $stdout, $stderr];
    }
}
