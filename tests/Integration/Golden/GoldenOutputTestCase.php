<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Golden;

use const PHP_BINARY;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Version;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Studio\Gesso\Tests\Integration\Fixture\Golden\EitherTest;
use Studio\Gesso\Tests\Integration\Fixture\Golden\PetsTest;

use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_replace_recursive;
use function array_values;
use function copy;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function implode;
use function is_dir;
use function is_resource;
use function ksort;
use function mkdir;
use function preg_replace;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function scandir;
use function sprintf;
use function str_replace;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;
use function version_compare;

/**
 * Golden-output harness (#880, design note §7.3): runs the fixture project
 * ({@see PetsTest}, {@see EitherTest} against `tests/fixtures/golden/golden.json`)
 * as real subprocesses and compares the normalised exit codes, stdout,
 * stderr and written reports with a committed file under
 * `tests/fixtures/golden/`.
 *
 * A case configures the project, runs one or more commands, and calls
 * {@see assertGolden()}. To accept a deliberate output change, rerun with
 * `GESSO_UPDATE_GOLDEN=1` and review the diff of the golden files.
 *
 * Normalisation removes only what varies between machines and runs; see
 * {@see normalise()}.
 */
abstract class GoldenOutputTestCase extends TestCase
{
    private const UPDATE_ENV = 'GESSO_UPDATE_GOLDEN';
    private const PREMATURE_END = "PHPUnit <version> by Sebastian Bergmann and contributors.\n\nFatal error: Premature end of PHP process while extensions were loaded.\n";
    private string $repoRoot = '';
    private string $project = '';
    private string $transcript = '';

    /** @var array<string, mixed> */
    private array $config = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = (string) realpath(__DIR__ . '/../../..');
        $this->project = sys_get_temp_dir() . '/gesso-golden-' . uniqid('', true);
        if (!@mkdir($this->project . '/build', 0o755, recursive: true) || realpath($this->project) === false) {
            $this->fail('Could not create the fixture project directory ' . $this->project);
        }
        $this->project = realpath($this->project);
        $this->transcript = '';

        $fixtures = $this->repoRoot . '/tests/Integration/Fixture/Golden';
        file_put_contents($this->project . '/phpunit.xml', sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<phpunit bootstrap="%s/vendor/autoload.php" cacheDirectory=".phpunit.cache" colors="false">'
            . '<testsuites><testsuite name="A"><file>%s/PetsTest.php</file></testsuite>'
            . '<testsuite name="B"><file>%s/EitherTest.php</file></testsuite></testsuites>'
            . '<extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/></extensions>'
            . "</phpunit>\n",
            $this->repoRoot,
            $fixtures,
            $fixtures,
        ));
        $this->configure([
            'spec' => ['base_path' => $this->repoRoot . '/tests/fixtures/golden', 'names' => ['golden'], 'default' => 'golden'],
            'strict' => ['required' => ['run' => 'warn']],
            'coverage' => [
                'report_output' => ['markdown' => 'build/coverage.md', 'json' => 'build/coverage.json'],
                'sidecar_dir' => 'sidecars',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->remove($this->project);
        parent::tearDown();
    }

    /**
     * Merge settings into the project's `gesso.php`.
     *
     * @param array<string, mixed> $settings
     */
    final protected function configure(array $settings): void
    {
        $this->config = array_replace_recursive($this->config, $settings);
        file_put_contents($this->project . '/gesso.php', "<?php\n\nreturn " . var_export($this->config, true) . ";\n");
    }

    /** Add a fixture test file as one more suite (`C`) of the project's PHPUnit run. */
    final protected function addFixtureSuite(string $file): void
    {
        $xml = $this->project . '/phpunit.xml';
        file_put_contents($xml, str_replace(
            '</testsuites>',
            sprintf('<testsuite name="C"><file>%s/tests/Integration/Fixture/Golden/%s</file></testsuite></testsuites>', $this->repoRoot, $file),
            (string) file_get_contents($xml),
        ));
    }

    /** Copy `tests/fixtures/golden/input/<input>` into the project as `<target>`. */
    final protected function copyInput(string $input, string $target): void
    {
        if (!copy($this->repoRoot . '/tests/fixtures/golden/input/' . $input, $this->project . '/' . $target)) {
            $this->fail('Could not copy the golden input ' . $input);
        }
    }

    /**
     * Run the project's PHPUnit and record the result.
     *
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    final protected function phpunit(array $arguments = [], array $env = []): void
    {
        $this->execute([$this->repoRoot . '/vendor/bin/phpunit', '-c', 'phpunit.xml', ...$arguments], $env);
    }

    /**
     * Run `bin/gesso` in the project directory and record the result.
     *
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    final protected function gesso(array $arguments, array $env = []): void
    {
        $this->execute([$this->repoRoot . '/bin/gesso', ...$arguments], $env);
    }

    /**
     * Workers write sidecars only (docs/parallel.md); a later merge would
     * overwrite any report they wrote, so check before it runs.
     */
    final protected function assertNoReportsWritten(): void
    {
        $this->assertSame([], array_values(array_diff(scandir($this->project . '/build') ?: [], ['.', '..'])), 'build/ before the merge');
    }

    /** Compare everything recorded, plus every file under `build/`, with `tests/fixtures/golden/<name>.txt`. */
    final protected function assertGolden(string $name): void
    {
        $actual = $this->transcript;
        $files = [];
        $build = $this->project . '/build/';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($build, FilesystemIterator::SKIP_DOTS)) as $path => $_) {
            $files[substr((string) $path, strlen($build))] = (string) file_get_contents((string) $path);
        }
        ksort($files);
        foreach ($files as $file => $contents) {
            $actual .= sprintf("=== file build/%s\n%s\n", $file, $this->normalise($contents));
        }

        $golden = $this->repoRoot . '/tests/fixtures/golden/' . $name . '.txt';
        if (getenv(self::UPDATE_ENV) === '1') {
            file_put_contents($golden, $actual);
        }
        $this->assertFileExists($golden, sprintf('No golden file; generate it with %s=1.', self::UPDATE_ENV));
        $this->assertSame(
            (string) file_get_contents($golden),
            $actual,
            sprintf('Output differs from %s. If the change is intended, regenerate with %s=1 and review the diff.', $name, self::UPDATE_ENV),
        );
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    private function execute(array $command, array $env): void
    {
        // A clean environment: no agent, CI, sidecar-token or step-summary
        // variable leaks in from the shell or runner that runs the suite.
        // PHP's own ini lookup variables pass through so the child loads the
        // same extensions as the parent.
        $environment = [
            'PATH' => (string) getenv('PATH'),
            ...array_filter(['PHPRC' => getenv('PHPRC'), 'PHP_INI_SCAN_DIR' => getenv('PHP_INI_SCAN_DIR')], 'is_string'),
            'GESSO_RUN_ID' => 'golden',
            'GITHUB_STEP_SUMMARY' => $this->project . '/build/step-summary.md',
            ...$env,
        ];
        $stdout = $this->project . '/.stdout';
        $stderr = $this->project . '/.stderr';
        $process = proc_open(
            [PHP_BINARY, ...$command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            $this->project,
            $environment,
        );
        if (!is_resource($process)) {
            $this->fail('Could not spawn ' . $command[0]);
        }
        $exit = proc_close($process);
        $out = $this->normalise((string) file_get_contents($stdout));

        // A Gesso FATAL while extensions load ends the run with status 1 and
        // no stdout. PHPUnit 13.5+ reports that same exit as a premature end
        // with status 2 (issue #954); record it in the < 13.5 shape so one
        // golden file covers the CI matrix. Anything else stays as is.
        if ($exit === 2 && $out === self::PREMATURE_END && version_compare(Version::id(), '13.5.0', '>=')) {
            $exit = 1;
            $out = '';
        }

        $this->transcript .= sprintf(
            "=== run %s%s\n--- exit %d\n--- stdout\n%s\n--- stderr\n%s\n",
            $this->normalise(implode(' ', $command)),
            implode('', array_map(static fn(string $k, string $v): string => sprintf(' [%s=%s]', $k, $v), array_keys($env), array_values($env))),
            $exit,
            $out,
            $this->normalise((string) file_get_contents($stderr)),
        );
    }

    /**
     * Remove nondeterminism only:
     *  - the temporary project directory and the repository root differ per
     *    run and per machine;
     *  - PHPUnit's version line and the PHP runtime line differ across the
     *    CI matrix (PHP 8.3-8.5, PHPUnit 12-13, lowest dependencies);
     *  - PHPUnit's wall time and peak memory differ per run;
     *  - the JSON report's `generated_at` is the wall clock, and `suggest`
     *    copies it to the Overlay's `info.version`;
     *  - the JSON report's `tool.version` is Composer's version of the
     *    checkout (`dev-<branch>` locally, something else on a CI merge
     *    ref or a tag).
     *
     * Two rules are not about nondeterminism:
     *  - stack-trace frames inside `src/` are dropped. Their file names and
     *    line numbers move with any internal edit, and the restructuring
     *    this harness guards must not have to regenerate golden files for
     *    that. The fixture test's own frame stays. Where PHPUnit numbers
     *    an issue by its `src/` origin (`1) <repo>/src/...:58`), the
     *    file and line become `<src>`;
     *  - the validator message after the pointer (`[/name] The data ...`)
     *    is opis/json-schema's prose, not gesso's, so a compatible opis
     *    update must not fail the harness. The code and pointer before
     *    it and the agent fields after ` | ` stay compared.
     */
    private function normalise(string $text): string
    {
        $text = str_replace([$this->project, $this->repoRoot], ['<project>', '<repo>'], $text);

        return (string) preg_replace(
            [
                '/^PHPUnit \S+ by Sebastian Bergmann and contributors\.$/m',
                '/^Runtime: .+$/m',
                '/^Time: .+, Memory: .+$/m',
                '/"generated_at": "[^"]+"/',
                '/("title": "Gesso suggestions for [^"]*",\s+"version": )"[^"]+"/',
                '/("name": "studio-design\/gesso",\s+"version": )"[^"]*"/',
                '/^<repo>\/src\/\S+:\d+\n/m',
                '/^(\d+\) )<repo>\/src\/\S+:\d+$/m',
                '/^(\[GSO\d+\] .*?\[\/[^\]]*\]) .+?(?= \| (?:request|response) |$)/m',
            ],
            [
                'PHPUnit <version> by Sebastian Bergmann and contributors.',
                'Runtime: <runtime>',
                'Time: <time>, Memory: <memory>',
                '"generated_at": "<timestamp>"',
                '$1"<timestamp>"',
                '$1"<version>"',
                '',
                '$1<src>',
                '$1 <validator message>',
            ],
            $text,
        );
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            if (file_exists($path)) {
                unlink($path);
            }

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
