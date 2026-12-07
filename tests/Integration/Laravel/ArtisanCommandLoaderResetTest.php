<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Internal\YamlAvailability;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Unit\Cli\InProcessCliLoaderResetTest;

use function dirname;

/**
 * Characterization (issue #905, item A1 §7.4 of the 2026-12-07 v3 design
 * note): what the Artisan commands that load a spec leave in the loader.
 * Same setup as {@see InProcessCliLoaderResetTest}:
 * the suite configures the loader on `<suite>` with prefix `/suite`, loads a
 * spec, and forces YAML off. Named fix F3 (item B8 #897) makes both commands
 * leave the loader as they found it; the rows that change are marked F3.
 *
 * `gesso:stubs` runs `StubsCommand`, so it resets like `gesso stubs`.
 * `gesso:routes` only calls `configure()`: the override applies inside it and
 * survives it, and the loader keeps the command's configuration.
 */
final class ArtisanCommandLoaderResetTest extends TestCase
{
    private const string SPECS = __DIR__ . '/../../fixtures/specs';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
        config()->set('gesso.spec.base_path', dirname(__DIR__, 2) . '/fixtures/specs');
        config()->set('gesso.spec.strip_prefixes', ['/command']);
    }

    protected function tearDown(): void
    {
        // reset() also clears the YAML override.
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    #[Test]
    public function gesso_stubs_resets_the_suite_loader_and_clears_the_yaml_override(): void
    {
        $this->assertSame(
            [
                // Inside: the override is cleared, so the YAML spec loads. B8 keeps this.
                'exit' => 0,
                // F3 (B8 #897): becomes ['basePath' => '<suite>', 'stripPrefixes' => ['/suite']].
                'loader after' => null,
                // F3 (B8 #897): becomes 'kept'.
                'yaml override after' => 'cleared',
            ],
            $this->observe('gesso:stubs', ['--spec' => 'petstore-yaml', '--dry-run' => true]),
        );
    }

    #[Test]
    public function gesso_routes_applies_the_yaml_override_and_leaves_its_own_configuration(): void
    {
        $command = ['basePath' => dirname(__DIR__, 2) . '/fixtures/specs', 'stripPrefixes' => ['/command']];

        $this->assertSame([
            'yaml spec' => [
                // Inside: the override applies, so the YAML spec fails to load. B8 keeps this.
                'exit' => 1,
                // F3 (B8 #897): becomes the suite's configuration.
                'loader after' => $command,
                // Unchanged by B8: routes never cleared the override.
                'yaml override after' => 'kept',
            ],
            'json spec' => [
                'exit' => 0,
                // F3 (B8 #897): becomes the suite's configuration.
                'loader after' => $command,
                'yaml override after' => 'kept',
            ],
        ], [
            'yaml spec' => $this->observe('gesso:routes', ['--spec' => ['petstore-yaml']]),
            'json spec' => $this->observe('gesso:routes', ['--spec' => ['petstore-3.0']]),
        ]);
    }

    #[Test]
    public function the_suite_state_is_what_f3_would_restore(): void
    {
        $this->assertSame(
            ['exit' => 0, 'loader after' => ['basePath' => self::SPECS, 'stripPrefixes' => ['/suite']], 'yaml override after' => 'kept'],
            $this->observe(null, []),
        );
    }

    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array{exit: int, 'loader after': null|array{basePath: mixed, stripPrefixes: mixed}, 'yaml override after': string}
     */
    private function observe(?string $command, array $parameters): array
    {
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(self::SPECS, ['/suite']);
        OpenApiSpecLoader::load('petstore-3.0');
        YamlAvailability::overrideForTesting(false);

        $exit = $command === null ? 0 : Artisan::call($command, $parameters);

        $configuration = OpenApiSpecLoader::exportConfiguration();

        return [
            'exit' => $exit,
            'loader after' => $configuration === null ? null : [
                'basePath' => $configuration['basePath'],
                'stripPrefixes' => $configuration['stripPrefixes'],
            ],
            'yaml override after' => YamlAvailability::isAvailable() ? 'cleared' : 'kept',
        ];
    }
}
