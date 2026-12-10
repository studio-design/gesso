<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use const JSON_THROW_ON_ERROR;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Internal\YamlAvailability;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Unit\Cli\InProcessCliLoaderResetTest;
use Throwable;

use function dirname;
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
 * note): what the Artisan commands that load a spec leave in the loader.
 * Same setup and observations as {@see InProcessCliLoaderResetTest}. Named
 * fix F3 (item B8 #897) makes both commands leave the loader as they found
 * it; the rows that change are marked F3.
 *
 * `gesso:stubs` runs `StubsCommand`, so it resets like `gesso stubs`.
 * `gesso:routes` only calls `configure()`: the override applies inside it and
 * survives it, and the loader keeps the command's configuration.
 */
final class ArtisanCommandLoaderResetTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        $this->dir = sys_get_temp_dir() . '/gesso-artisan-loader-reset-' . uniqid('', true);
        mkdir($this->dir);
        config()->set('gesso.spec.base_path', dirname(__DIR__, 2) . '/fixtures/specs');
        config()->set('gesso.spec.strip_prefixes', ['/command']);
    }

    protected function tearDown(): void
    {
        // reset() also clears the YAML override.
        OpenApiSpecLoader::reset();
        @unlink($this->dir . '/suite.json');
        @rmdir($this->dir);
        parent::tearDown();
    }

    #[Test]
    public function gesso_stubs_resets_the_suite_loader_and_clears_the_yaml_override(): void
    {
        $this->assertSame(
            [
                // Inside: the override is cleared, so the YAML spec loads. B8 keeps this.
                'exit' => 0,
                // F3 (B8 #897): the four rows below become the suite's state
                // pinned in the_suite_state_is_what_f3_would_restore().
                'loader after' => null,
                'strip prefixes after' => [],
                'suite spec after' => 'unavailable',
                'yaml override after' => 'cleared',
            ],
            $this->loaderStateAfter('gesso:stubs', ['--spec' => 'petstore-yaml', '--dry-run' => true]),
        );
    }

    #[Test]
    public function gesso_routes_applies_the_yaml_override_and_leaves_its_own_configuration(): void
    {
        $command = ['basePath' => dirname(__DIR__, 2) . '/fixtures/specs', 'stripPrefixes' => ['/command']];

        $yaml = $this->loaderStateAfter('gesso:routes', ['--spec' => ['petstore-yaml']]);
        // The failure is the override, not some other load error.
        $this->assertStringContainsString('Loading YAML documents requires symfony/yaml', Artisan::output());

        $this->assertSame([
            'yaml spec' => [
                // Inside: the override applies, so the YAML spec fails to load. B8 keeps this.
                'exit' => 1,
                // F3 (B8 #897): the loader, prefix and suite spec rows become the suite's.
                'loader after' => $command,
                'strip prefixes after' => ['/command'],
                'suite spec after' => 'unavailable',
                // Unchanged by B8: routes never cleared the override.
                'yaml override after' => 'kept',
            ],
            'json spec' => [
                'exit' => 0,
                // F3 (B8 #897): the loader, prefix and suite spec rows become the suite's.
                'loader after' => $command,
                'strip prefixes after' => ['/command'],
                'suite spec after' => 'unavailable',
                'yaml override after' => 'kept',
            ],
        ], [
            'yaml spec' => $yaml,
            'json spec' => $this->loaderStateAfter('gesso:routes', ['--spec' => ['petstore-3.0']]),
        ]);
    }

    #[Test]
    public function the_suite_state_is_what_f3_would_restore(): void
    {
        $this->assertSame(
            [
                'exit' => 0,
                'loader after' => ['basePath' => $this->dir, 'stripPrefixes' => ['/suite']],
                'strip prefixes after' => ['/suite'],
                'suite spec after' => 'cached',
                'yaml override after' => 'kept',
            ],
            $this->loaderStateAfter(null, []),
        );
    }

    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array{exit: int, 'loader after': null|array{basePath: mixed, stripPrefixes: mixed}, 'strip prefixes after': list<string>, 'suite spec after': string, 'yaml override after': string}
     */
    private function loaderStateAfter(?string $command, array $parameters): array
    {
        OpenApiSpecLoader::reset();
        $this->writeSuiteSpec('loaded');
        OpenApiSpecLoader::configure($this->dir, ['/suite']);
        OpenApiSpecLoader::load('suite');
        $this->writeSuiteSpec('rewritten');
        YamlAvailability::overrideForTesting(false);

        $exit = $command === null ? 0 : Artisan::call($command, $parameters);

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
