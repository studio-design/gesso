<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function base_path;
use function config;
use function dirname;
use function file_put_contents;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

/**
 * A Laravel suite without the PHPUnit extension: the service provider gives
 * the loader what gesso.php says (issue #1205).
 */
final class SpecLoaderConfigurationTest extends TestCase
{
    use ValidatesOpenApiSchema;
    private string $root = '';

    protected function setUp(): void
    {
        // What a process looks like when no extension or bootstrap ran.
        OpenApiSpecLoader::reset();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
        @unlink($this->root . '/gesso.php');
        @rmdir($this->root);
    }

    #[Test]
    public function a_response_is_validated_without_the_phpunit_extension(): void
    {
        Route::get('/prefixed/v1/pets', static fn(): array => ['data' => [['id' => 'one', 'name' => 'Fido', 'tag' => null]]]);

        $response = $this->getJson('/prefixed/v1/pets');

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('/data/0/id');
        $this->assertOpenApiResponse($response);
    }

    #[Test]
    #[TestWith(['openapi/bundled', '/openapi/bundled'])]
    #[TestWith([null, '/openapi'])]
    public function a_relative_or_missing_base_path_means_what_it_means_to_the_artisan_commands(?string $configured, string $expected): void
    {
        config()->set('gesso.spec.base_path', $configured);
        OpenApiSpecLoader::reset();

        $this->bootProvider();

        $this->assertSame(base_path() . $expected, OpenApiSpecLoader::getBasePath());
    }

    #[Test]
    public function a_loader_configured_before_the_application_keeps_its_configuration_and_its_specs(): void
    {
        OpenApiSpecLoader::configure(dirname(__DIR__, 2) . '/fixtures/specs', ['/bootstrap'], maxRemoteRefBytes: 123);
        $before = OpenApiSpecLoader::exportConfiguration();
        $matcher = OpenApiSpecLoader::pathMatcher('petstore-3.0');
        config()->set('gesso.spec.base_path', '/elsewhere');

        $this->bootProvider();

        $this->assertSame($before, OpenApiSpecLoader::exportConfiguration());
        $this->assertSame($matcher, OpenApiSpecLoader::pathMatcher('petstore-3.0'));
    }

    #[Test]
    public function a_second_application_keeps_the_loaded_specs_unless_its_settings_differ(): void
    {
        $matcher = OpenApiSpecLoader::pathMatcher('petstore-3.0');

        $this->bootProvider();
        $this->assertSame($matcher, OpenApiSpecLoader::pathMatcher('petstore-3.0'));

        config()->set('gesso.spec.base_path', '/elsewhere');
        $this->bootProvider();
        $this->assertSame('/elsewhere', OpenApiSpecLoader::getBasePath());
    }

    /**
     * Also makes the application root a directory with nothing but a gesso.php:
     * Testbench registers the providers before it calls defineEnvironment().
     */
    protected function getPackageProviders($app): array
    {
        $this->root = sys_get_temp_dir() . '/gesso-loader-' . uniqid('', true);
        mkdir($this->root);
        file_put_contents($this->root . '/gesso.php', '<?php return ' . var_export(['spec' => [
            'base_path' => dirname(__DIR__, 2) . '/fixtures/specs',
            'default' => 'petstore-3.0',
            'strip_prefixes' => ['/prefixed'],
        ]], true) . ';');
        $bootstrapPath = $app->bootstrapPath();
        $app->setBasePath($this->root);
        $app->useBootstrapPath($bootstrapPath);

        return [GessoServiceProvider::class];
    }

    private function bootProvider(): void
    {
        (new GessoServiceProvider($this->app))->boot();
    }
}
