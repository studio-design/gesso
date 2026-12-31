<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel;

use const FILTER_VALIDATE_BOOLEAN;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Fuzz\SchemaValueValidator;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\Laravel\Commands\GessoConfigMigrateCommand;
use Studio\Gesso\Laravel\Commands\GessoRulesCommand;
use Studio\Gesso\Laravel\Commands\OpenApiRoutesCommand;
use Studio\Gesso\Laravel\Commands\OpenApiStubsCommand;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;

use function array_filter;
use function array_is_list;
use function array_values;
use function ctype_digit;
use function filter_var;
use function in_array;
use function is_array;
use function is_file;
use function is_int;
use function is_string;

class GessoServiceProvider extends ServiceProvider
{
    private const CONFIG_KEY = 'gesso';
    private const LEGACY_CONFIG_KEY = 'openapi-contract-testing';

    /** @var null|array{array{string, list<string>}, null|array<string, mixed>} what the provider asked of the loader, and the loader's state after it */
    private static ?array $loaderConfiguration = null;

    public function register(): void
    {
        /** @var Repository $configuration */
        $configuration = $this->app->make('config');

        if ($configuration->has(self::LEGACY_CONFIG_KEY)) {
            throw new LogicException(
                'Gesso v2 detected the legacy Laravel configuration key '
                . '"openapi-contract-testing". Before installing v2, clear Laravel\'s '
                . 'configuration cache, rename config/openapi-contract-testing.php to '
                . 'config/gesso.php, and update direct config lookups to use [gesso].',
            );
        }

        // config:cache stores these resolved values in Laravel's repository.
        // Do not execute the root file again while using that snapshot.
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        // Before gesso.php is merged in, a present key is one the app set —
        // a published v2 config/gesso.php, whose flat keys v3 removed. The
        // command that migrates that file must still be able to boot.
        if (!$this->runningConfigMigrate()) {
            LaravelConfig::rejectRemovedKeys();
        }

        $path = $this->app->basePath(GessoConfig::FILENAME);
        $existing = $configuration->get(self::CONFIG_KEY, []);
        $detectSpec = !is_array($existing['spec'] ?? null) || !GessoConfig::selectsSpec($existing['spec']);
        $shared = is_file($path) ? GessoConfig::loadAtBoot($path, $detectSpec) : GessoConfig::unconfigured($this->app->basePath(), $detectSpec);

        // Values the app already set under the same key paths keep priority;
        // lists are replaced whole, never concatenated.
        $configuration->set(self::CONFIG_KEY, self::merge($shared->toArray(), is_array($existing) ? $existing : []));
    }

    public function boot(): void
    {
        // Process-wide, like the PHPUnit extension's setting of the same key.
        $redactNames = LaravelConfig::get('validation.redact_names');
        ValidationPolicyDefaults::configureRedactNames(is_array($redactNames) ? array_values(array_filter($redactNames, 'is_string')) : null);
        // The root gesso.php was validated when it was read. A value an
        // application set through config() is taken as that file would take
        // it, and one it got wrong keeps the default, as a wrong
        // `validation.max_errors` does.
        SchemaValueValidator::configureCacheMemory(self::nonNegativeInt(LaravelConfig::get('fuzz.cache_memory_mb')));
        SchemaValidatorRunner::configureSharedBudget(self::nonNegativeInt(LaravelConfig::get('validation.schema_cache_kb')));

        $cacheDirectory = LaravelConfig::get('spec.cache_dir');
        YamlDocumentCache::configure(
            filter_var(LaravelConfig::get('spec.cache', true), FILTER_VALIDATE_BOOLEAN),
            is_string($cacheDirectory) && $cacheDirectory !== '' ? $cacheDirectory : null,
        );

        $this->configureSpecLoader();

        $this->publishes([
            __DIR__ . '/config.php' => $this->app->basePath(GessoConfig::FILENAME),
        ], self::CONFIG_KEY);

        if ($this->app->runningInConsole()) {
            $this->commands([OpenApiRoutesCommand::class, OpenApiStubsCommand::class, GessoConfigMigrateCommand::class, GessoRulesCommand::class]);
        }
    }

    private static function nonNegativeInt(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= 0 ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $base
     * @param array<array-key, mixed> $override
     *
     * @return array<array-key, mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            $base[$key] = is_array($value) && !array_is_list($value) && is_array($base[$key] ?? null)
                ? self::merge($base[$key], $value)
                : $value;
        }

        return $base;
    }

    /**
     * Give the loader `spec.base_path` and `spec.strip_prefixes`, so a suite
     * validates without the PHPUnit extension (issue #1205). A configuration
     * from the extension or a bootstrap script wins. One from an earlier
     * application in this process is kept with its loaded specs, unless the
     * settings differ.
     */
    private function configureSpecLoader(): void
    {
        $current = OpenApiSpecLoader::exportConfiguration();
        if ($current !== null && $current !== (self::$loaderConfiguration[1] ?? null)) {
            return;
        }

        $wanted = LaravelConfig::specLoader($this->app);
        if ($current !== null && $wanted === (self::$loaderConfiguration[0] ?? null)) {
            return;
        }

        OpenApiSpecLoader::configure(...$wanted);
        self::$loaderConfiguration = [$wanted, OpenApiSpecLoader::exportConfiguration()];
    }

    /** `php artisan [options] gesso:config-migrate` — the console has no resolved command yet during register(). */
    private function runningConfigMigrate(): bool
    {
        $argv = $_SERVER['argv'] ?? [];

        return $this->app->runningInConsole() && is_array($argv) && in_array(GessoConfigMigrateCommand::NAME, $argv, true);
    }
}
