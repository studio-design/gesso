<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use Illuminate\Support\ServiceProvider;
use LogicException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Fuzz\SchemaValueValidator;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Laravel\LaravelConfig;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

use function base_path;
use function config;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function json_encode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class GessoServiceProviderIntegrationTest extends TestCase
{
    protected function tearDown(): void
    {
        SchemaValueValidator::configureCacheMemory(null);
        SchemaValidatorRunner::configureSharedBudget(null);
        YamlDocumentCache::configure(false);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideProvider_names_the_failure_code_of_a_broken_gesso_phpCases(): iterable
    {
        yield 'wrong setting' => ["<?php return ['spec' => ['names' => 5]];", 'GSO901'];
        yield 'syntax error' => ['<?php return [', 'GSO010'];
    }

    #[Test]
    public function provider_merges_gesso_php_defaults_under_the_gesso_key(): void
    {
        $this->provider()->register();

        // The `gesso` namespace has the shape of gesso.php itself, every key
        // at its documented default when the application has no root file.
        $this->assertSame(
            file_get_contents(dirname(__DIR__, 2) . '/fixtures/compatibility/v2-laravel-config.json'),
            json_encode(
                config('gesso'),
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ) . "\n",
        );
        $this->assertNull(config('openapi-contract-testing'));
    }

    #[Test]
    public function provider_preserves_application_overrides_under_the_gesso_key(): void
    {
        config()->set('gesso', [
            'spec' => ['default' => 'application-spec'],
            'validation' => ['max_errors' => 7],
        ]);

        $this->provider()->register();

        $this->assertSame('application-spec', config('gesso.spec.default'));
        $this->assertSame(7, config('gesso.validation.max_errors'));
        $this->assertTrue(config('gesso.laravel.auto_assert'));
        $this->assertSame('warn', config('gesso.laravel.require_skip_reason'));
        $this->assertSame('off', config('gesso.laravel.rule_rejections'));
    }

    #[Test]
    public function provider_rejects_every_removed_flat_key_with_its_replacement(): void
    {
        // A published v2 config/gesso.php: v3 fails instead of ignoring it.
        config()->set('gesso', [
            'max_errors' => 7,
            'auto_assert' => true,
            'auto_inject_dummy_bearer' => true,
            'route_parity' => ['excluded_route_names' => ['horizon.*']],
        ]);

        try {
            $this->provider()->register();
            $this->fail('Expected a LogicException.');
        } catch (LogicException $e) {
            $this->assertStringStartsWith('[GSO901] ', $e->getMessage());
            $this->assertStringContainsString("'max_errors' -> validation.max_errors", $e->getMessage());
            $this->assertStringContainsString("'auto_assert' -> laravel.auto_assert", $e->getMessage());
            $this->assertStringContainsString(
                "'auto_inject_dummy_bearer' -> laravel.auto_inject_dummy_credentials = 'bearer'",
                $e->getMessage(),
            );
            $this->assertStringContainsString("'route_parity' -> laravel.route_parity", $e->getMessage());
        }
    }

    #[Test]
    public function a_flat_key_set_at_test_time_fails_the_read(): void
    {
        $this->provider()->register();
        config()->set('gesso.auto_assert', true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("'auto_assert' -> laravel.auto_assert");

        LaravelConfig::get('laravel.auto_assert');
    }

    #[Test]
    public function provider_applies_the_fuzz_cache_memory_setting(): void
    {
        config()->set('gesso', ['fuzz' => ['cache_memory_mb' => 48]]);

        $this->provider()->register();
        $this->provider()->boot();

        $this->assertSame(48 * 1024 * 1024, self::fuzzCacheBudget());

        // As an environment variable would deliver it.
        config()->set('gesso.fuzz.cache_memory_mb', '64');
        $this->provider()->boot();

        $this->assertSame(64 * 1024 * 1024, self::fuzzCacheBudget());
    }

    #[Test]
    public function provider_keeps_the_default_fuzz_cache_memory_for_a_value_that_is_not_megabytes(): void
    {
        config()->set('gesso', ['fuzz' => ['cache_memory_mb' => 'lots']]);

        $this->provider()->register();
        $this->provider()->boot();

        $this->assertSame(SchemaValueValidator::DEFAULT_MAX_CACHED_BYTES, self::fuzzCacheBudget());
    }

    #[Test]
    #[DataProvider('provideProvider_names_the_failure_code_of_a_broken_gesso_phpCases')]
    public function provider_names_the_failure_code_of_a_broken_gesso_php(string $contents, string $code): void
    {
        $directory = sys_get_temp_dir() . '/gesso-broken-config-' . uniqid();
        mkdir($directory);
        file_put_contents($directory . '/gesso.php', $contents);
        $basePath = $this->app->basePath();
        $this->app->setBasePath($directory);

        try {
            $this->provider()->register();
            $this->fail('Expected the broken gesso.php to stop the boot.');
        } catch (InvalidGessoConfigurationException $e) {
            $this->assertStringStartsWith("[{$code}] ", $e->getMessage());
        } finally {
            $this->app->setBasePath($basePath);
            unlink($directory . '/gesso.php');
            rmdir($directory);
        }
    }

    #[Test]
    public function provider_sets_the_fuzz_cache_memory_after_the_phpunit_extension(): void
    {
        // The extension runs first and may have read another gesso.php (its
        // `config` parameter); in a Laravel test the application's wins.
        SchemaValueValidator::configureCacheMemory(64);

        $this->provider()->register();
        $this->provider()->boot();

        $this->assertSame(SchemaValueValidator::DEFAULT_MAX_CACHED_BYTES, self::fuzzCacheBudget());
    }

    #[Test]
    public function provider_applies_the_schema_cache_setting_after_the_phpunit_extension(): void
    {
        SchemaValidatorRunner::configureSharedBudget(256);
        config()->set('gesso', ['validation' => ['schema_cache_kb' => 48]]);

        $this->provider()->register();
        $this->provider()->boot();

        $this->assertSame(48 * 1024, self::sharedSchemaBudget());

        // As an environment variable would deliver it.
        config()->set('gesso.validation.schema_cache_kb', '64');
        $this->provider()->boot();

        $this->assertSame(64 * 1024, self::sharedSchemaBudget());

        config()->set('gesso.validation.schema_cache_kb', 'lots');
        $this->provider()->boot();

        $this->assertSame(SchemaValidatorRunner::DEFAULT_MAX_SHARED_BYTES, self::sharedSchemaBudget());
    }

    #[Test]
    public function provider_applies_the_yaml_spec_cache_settings(): void
    {
        $this->provider()->register();
        $this->provider()->boot();
        $this->assertStringStartsWith(sys_get_temp_dir() . '/gesso-yaml', (string) YamlDocumentCache::directory());

        config()->set('gesso.spec.cache_dir', '/elsewhere');
        $this->provider()->boot();
        $this->assertStringStartsWith('/elsewhere/gesso-yaml', (string) YamlDocumentCache::directory());

        // As an environment variable would deliver it.
        config()->set('gesso.spec.cache', 'false');
        $this->provider()->boot();
        $this->assertNull(YamlDocumentCache::directory());
    }

    #[Test]
    public function provider_publishes_a_root_gesso_php_under_the_gesso_tag(): void
    {
        $source = dirname(__DIR__, 3) . '/src/Laravel/config.php';

        $this->provider()->boot();

        $this->assertSame(
            [$source => base_path('gesso.php')],
            ServiceProvider::pathsToPublish(GessoServiceProvider::class, 'gesso'),
        );
        $this->assertSame(
            [],
            ServiceProvider::pathsToPublish(
                GessoServiceProvider::class,
                'openapi-contract-testing',
            ),
        );

        // The published template is itself a valid gesso.php.
        $this->assertSame('/app/openapi', GessoConfig::fromArray(require $source, '/app')->string('spec.base_path'));
    }

    #[Test]
    public function provider_rejects_the_legacy_configuration_key(): void
    {
        config()->set('openapi-contract-testing', ['default_spec' => 'legacy']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('rename config/openapi-contract-testing.php to config/gesso.php');

        $this->provider()->register();
    }

    #[Test]
    public function provider_rejects_dual_configuration_keys_without_choosing_precedence(): void
    {
        config()->set('openapi-contract-testing', ['default_spec' => 'legacy']);
        config()->set('gesso', ['default_spec' => 'canonical']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('legacy Laravel configuration key "openapi-contract-testing"');

        $this->provider()->register();
    }

    private static function sharedSchemaBudget(): int
    {
        /** @var int */
        return (new ReflectionProperty(SchemaValidatorRunner::class, 'maxSharedBytes'))->getValue();
    }

    private static function fuzzCacheBudget(): int
    {
        /** @var int */
        return (new ReflectionProperty(SchemaValueValidator::class, 'maxCachedBytes'))->getValue();
    }

    private function provider(): GessoServiceProvider
    {
        return new GessoServiceProvider($this->app);
    }
}
