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
use Studio\Gesso\Cli\PhpstanAliasesCommand;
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
 * The `bin/gesso` commands that load a spec leave the loader as they found it
 * when a test runs them in-process (named fix F3, issue #897).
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
    public function each_command_lifts_the_yaml_override_inside_and_leaves_the_suite_loader_as_it_was(): void
    {
        $sink = static function (string $message): void {};
        // Exit 0: the override did not apply inside, so the YAML spec loaded.
        $untouched = $this->loaderStateAfter(static fn(): int => 0);

        $this->assertSame([
            'doctor' => $untouched,
            'stubs' => $untouched,
            'coverage:gate' => $untouched,
            'fuzz:export' => $untouched,
            'phpstan:aliases' => $untouched,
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
            'phpstan:aliases' => $this->loaderStateAfter(static fn(): int => (new PhpstanAliasesCommand($sink, $sink))->run(PhpstanAliasesCommand::parseArgv([
                '--spec=' . self::YAML_SPEC,
            ]))),
        ]);
    }

    #[Test]
    public function the_suite_state_each_command_has_to_restore(): void
    {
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
