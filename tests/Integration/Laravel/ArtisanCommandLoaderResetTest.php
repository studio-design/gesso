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
 * The Artisan commands that load a spec leave the loader as they found it
 * (named fix F3, issue #897). Same setup and observations as
 * {@see InProcessCliLoaderResetTest}.
 *
 * `gesso:stubs` runs `StubsCommand`, so it lifts the YAML override like
 * `gesso stubs`. The override applies inside `gesso:routes`.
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
    public function gesso_stubs_lifts_the_yaml_override_inside_and_leaves_the_suite_loader_as_it_was(): void
    {
        $this->assertSame(
            [
                // The override did not apply inside, so the YAML spec loaded.
                'exit' => 0,
                'loader after' => ['basePath' => $this->dir, 'stripPrefixes' => ['/suite']],
                'strip prefixes after' => ['/suite'],
                'suite spec after' => 'cached',
                'yaml override after' => 'kept',
            ],
            $this->loaderStateAfter('gesso:stubs', ['--spec' => 'petstore-yaml', '--dry-run' => true]),
        );
    }

    #[Test]
    public function gesso_routes_applies_the_yaml_override_and_leaves_the_suite_loader_as_it_was(): void
    {
        $yaml = $this->loaderStateAfter('gesso:routes', ['--spec' => ['petstore-yaml']]);
        // The failure is the override, not some other load error.
        $this->assertStringContainsString('Loading YAML documents requires symfony/yaml', Artisan::output());

        $this->assertSame([
            'yaml spec' => [
                // The override applies inside, so the YAML spec fails to load.
                'exit' => 1,
                'loader after' => ['basePath' => $this->dir, 'stripPrefixes' => ['/suite']],
                'strip prefixes after' => ['/suite'],
                'suite spec after' => 'cached',
                'yaml override after' => 'kept',
            ],
            'json spec' => [
                'exit' => 0,
                'loader after' => ['basePath' => $this->dir, 'stripPrefixes' => ['/suite']],
                'strip prefixes after' => ['/suite'],
                'suite spec after' => 'cached',
                'yaml override after' => 'kept',
            ],
        ], [
            'yaml spec' => $yaml,
            'json spec' => $this->loaderStateAfter('gesso:routes', ['--spec' => ['petstore-3.0']]),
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
