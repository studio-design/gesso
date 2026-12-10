<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_THROW_ON_ERROR;

use Closure;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Cli\FuzzExportCommand;
use Studio\Gesso\Cli\StubsCommand;
use Studio\Gesso\Internal\YamlAvailability;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Integration\Laravel\ArtisanCommandLoaderResetTest;
use Throwable;

use function file_put_contents;
use function is_array;
use function json_encode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Characterization (issue #905, item A1 §7.4 of the 2026-12-07 v3 design
 * note): what the `bin/gesso` commands that load a spec leave in the loader
 * when a test runs them in-process. Each one calls `OpenApiSpecLoader::reset()`
 * on the way out, so the suite's loader configuration and its YAML test
 * override are gone afterwards. Named fix F3 (item B8 #897) makes them leave
 * the loader as they found it; the rows that change are marked F3.
 *
 * Before each command the suite configures the loader on its own directory
 * with prefix `/suite`, loads its spec, rewrites that file on disk, and forces
 * YAML off. Each command then reads `petstore-yaml.yaml`: exit 0 means the
 * override did not apply inside. Afterwards the suite loads its spec again:
 * `cached` is the version it loaded, `reread` the rewritten file, and
 * `unavailable` means the load threw.
 * `gesso:stubs` and `gesso:routes` are in
 * {@see ArtisanCommandLoaderResetTest}.
 */
final class InProcessCliLoaderResetTest extends TestCase
{
    private const string SPECS = __DIR__ . '/../../fixtures/specs';
    private const string YAML_SPEC = self::SPECS . '/petstore-yaml.yaml';
    private string $dir = '';
    private string $coverage = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        $this->dir = sys_get_temp_dir() . '/gesso-cli-loader-reset-' . uniqid('', true);
        mkdir($this->dir);
        $this->coverage = $this->dir . '/coverage.json';
        file_put_contents($this->coverage, json_encode([
            'schema_version' => 3,
            'specs' => ['petstore-yaml' => ['endpoints' => []]],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        // reset() also clears the YAML override.
        OpenApiSpecLoader::reset();
        OpenApiSchemaConverter::resetWarningStateForTesting();
        @unlink($this->coverage);
        @unlink($this->dir . '/suite.json');
        @rmdir($this->dir);
        parent::tearDown();
    }

    #[Test]
    public function each_command_resets_the_suite_loader_and_clears_the_yaml_override(): void
    {
        $sink = static function (string $message): void {};
        // Inside: the override is cleared before the spec loads, so the YAML
        // spec loads (exit 0). B8 keeps this.
        // After: F3 (B8 #897) flips the four "after" rows to the suite's
        // state pinned in the_suite_state_is_what_f3_would_restore().
        $today = ['exit' => 0, 'loader after' => null, 'strip prefixes after' => [], 'suite spec after' => 'unavailable', 'yaml override after' => 'cleared'];

        $this->assertSame([
            'doctor' => $today,
            'stubs' => $today,
            'coverage:gate' => $today,
            'fuzz:export' => $today,
        ], [
            'doctor' => $this->loaderStateAfter(static fn(): int => (new DoctorCommand($sink, $sink))->run([
                'specs' => [self::YAML_SPEC],
                'format' => 'json',
            ])),
            'stubs' => $this->loaderStateAfter(static fn(): int => (new StubsCommand($sink, $sink))->run(StubsCommand::parseArgv([
                '--spec=' . self::YAML_SPEC,
                '--dry-run',
            ]))),
            'coverage:gate' => $this->loaderStateAfter(fn(): int => (new CoverageGateCommand($sink, $sink))->run(CoverageGateCommand::parseArgv([
                '--base-spec=' . self::YAML_SPEC,
                '--spec=' . self::YAML_SPEC,
                '--coverage=' . $this->coverage,
            ]))),
            'fuzz:export' => $this->loaderStateAfter(static fn(): int => (new FuzzExportCommand($sink, $sink))->run(FuzzExportCommand::parseArgv([
                '--spec=' . self::YAML_SPEC,
                '--cases=1',
            ]))),
        ]);
    }

    #[Test]
    public function the_suite_state_is_what_f3_would_restore(): void
    {
        // Pins the "before" state each row above starts from, so the F3 rows
        // have a concrete value to flip to.
        $this->assertSame(
            [
                'exit' => 0,
                'loader after' => ['basePath' => $this->dir, 'stripPrefixes' => ['/suite']],
                'strip prefixes after' => ['/suite'],
                'suite spec after' => 'cached',
                'yaml override after' => 'kept',
            ],
            $this->loaderStateAfter(static fn(): int => 0),
        );
    }

    /**
     * @param Closure(): int $command
     *
     * @return array{exit: int, 'loader after': null|array{basePath: mixed, stripPrefixes: mixed}, 'strip prefixes after': list<string>, 'suite spec after': string, 'yaml override after': string}
     */
    private function loaderStateAfter(Closure $command): array
    {
        OpenApiSpecLoader::reset();
        $this->writeSuiteSpec('loaded');
        OpenApiSpecLoader::configure($this->dir, ['/suite']);
        OpenApiSpecLoader::load('suite');
        $this->writeSuiteSpec('rewritten');
        YamlAvailability::overrideForTesting(false);

        $exit = $command();

        $configuration = OpenApiSpecLoader::exportConfiguration();

        return [
            'exit' => $exit,
            'loader after' => $configuration === null ? null : [
                'basePath' => $configuration['basePath'],
                'stripPrefixes' => $configuration['stripPrefixes'],
            ],
            // exportConfiguration() is null without a base path, prefixes or not.
            'strip prefixes after' => OpenApiSpecLoader::getStripPrefixes(),
            'suite spec after' => $this->suiteSpecAfter(),
            'yaml override after' => YamlAvailability::isAvailable() ? 'cleared' : 'kept',
        ];
    }

    private function writeSuiteSpec(string $title): void
    {
        file_put_contents($this->dir . '/suite.json', json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => $title, 'version' => '1'],
            'paths' => [],
        ], JSON_THROW_ON_ERROR));
    }

    private function suiteSpecAfter(): string
    {
        try {
            $info = OpenApiSpecLoader::load('suite')['info'] ?? [];
        } catch (Throwable) {
            return 'unavailable';
        }

        return is_array($info) && ($info['title'] ?? null) === 'loaded' ? 'cached' : 'reread';
    }
}
