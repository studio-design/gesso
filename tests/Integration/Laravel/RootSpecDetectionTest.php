<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function base_path;
use function config;
use function file_put_contents;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/** An application with an openapi.yaml, the trait, and no gesso.php (issue #1220). */
final class RootSpecDetectionTest extends TestCase
{
    use ValidatesOpenApiSchema;
    private string $root = '';

    protected function setUp(): void
    {
        OpenApiSpecLoader::reset();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
        @unlink($this->root . '/openapi.yaml');
        @unlink($this->root . '/openapi.json');
        @rmdir($this->root);
    }

    #[Test]
    public function a_response_that_does_not_match_fails(): void
    {
        Route::get('/pets', static fn(): array => ['id' => 'one']);

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('/id');
        $this->getJson('/pets');
    }

    #[Test]
    public function the_artisan_commands_read_the_same_document(): void
    {
        Route::get('/pets', static fn(): array => ['id' => 1]);

        $this->assertSame(0, Artisan::call('gesso:routes', ['--fail-on-unimplemented' => true]));
        $this->assertStringContainsString('openapi', Artisan::output());
    }

    #[Test]
    public function a_spec_that_the_application_configures_wins(): void
    {
        config()->set('gesso', ['spec' => ['default' => 'front']]);

        (new GessoServiceProvider($this->app))->register();

        $this->assertSame('front', config('gesso.spec.default'));
        $this->assertNull(config('gesso.spec.base_path'));
    }

    #[Test]
    public function two_documents_are_named_and_neither_is_used(): void
    {
        file_put_contents(base_path('openapi.json'), '{}');
        config()->set('gesso', []);
        (new GessoServiceProvider($this->app))->register();

        $this->assertNull(config('gesso.spec.default'));
        $this->assertSame(1, Artisan::call('gesso:routes'));
        $this->assertStringContainsString('openapi.yaml and openapi.json', Artisan::output());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('The project root has openapi.yaml and openapi.json');
        $this->getJson('/pets');
    }

    /** Testbench registers the providers before it calls defineEnvironment(). */
    protected function getPackageProviders($app): array
    {
        $this->root = sys_get_temp_dir() . '/gesso-root-spec-' . uniqid('', true);
        mkdir($this->root);
        file_put_contents($this->root . '/openapi.yaml', <<<'YAML'
            openapi: 3.1.0
            info: {title: t, version: '1'}
            paths:
              /pets:
                get:
                  responses:
                    '200':
                      description: ok
                      content:
                        application/json:
                          schema: {type: object, properties: {id: {type: integer}}}
            YAML);
        $bootstrapPath = $app->bootstrapPath();
        $app->setBasePath($this->root);
        $app->useBootstrapPath($bootstrapPath);

        return [GessoServiceProvider::class];
    }
}
