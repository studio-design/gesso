<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\Commands;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use JsonException;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\Laravel\LaravelConfig;
use Studio\Gesso\Laravel\RouteParity\LaravelRouteParityAnalyzer;
use Studio\Gesso\Laravel\RouteParity\RouteParityResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Throwable;

use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_encode;
use function trim;

/**
 * @internal Registered by GessoServiceProvider. Use the `gesso:routes`
 *           Artisan command rather than constructing this class directly.
 */
final class OpenApiRoutesCommand extends Command
{
    use ReadsSpecConfiguration;

    /** Issue #504: the pre-v3 spelling, accepted through v3 and removed in v4. */
    protected $aliases = ['openapi:routes'];
    protected $signature = 'gesso:routes
        {--spec=* : Spec name to compare; repeat for multiple specs}
        {--prefix= : Only include Laravel routes under this URI prefix}
        {--middleware=* : Only include routes using all of these middleware names}
        {--domain=* : Only include routes registered for these exact domains}
        {--exclude-route=* : Exclude route names; * wildcards are supported}
        {--exclude-operation=* : Classify unmatched operationIds as external; * wildcards are supported}
        {--exclude-openapi-path=* : Classify unmatched OpenAPI paths as external; * wildcards are supported}
        {--format=text : Output format: text or json}
        {--fail-on-undocumented : Fail when a Laravel route is absent from OpenAPI}
        {--fail-on-unimplemented : Fail when an OpenAPI operation has no Laravel route}
        {--fail-on-ambiguous : Fail when a Laravel route cannot be matched to exactly one OpenAPI operation}';
    protected $description = 'Compare registered Laravel routes with OpenAPI operations';

    public function handle(
        Application $application,
        Router $router,
        LaravelRouteParityAnalyzer $analyzer,
    ): int {
        LegacyIdentity::warnIfLegacyCommand((string) $this->input->getFirstArgument());

        $format = trim((string) $this->option('format'));
        if (!in_array($format, ['text', 'json'], true)) {
            $this->components->error("Unsupported format '{$format}'. Use text or json.");

            return self::INVALID;
        }

        try {
            $specNames = $this->specNames();
            [$basePath, $stripPrefixes] = $this->loaderConfiguration($application);
            $specs = OpenApiSpecLoader::using(static function () use ($basePath, $stripPrefixes, $specNames): array {
                OpenApiSpecLoader::configure($basePath, $stripPrefixes);

                $specs = [];
                foreach ($specNames as $specName) {
                    $specs[$specName] = OpenApiSpecLoader::load($specName);
                }

                return $specs;
            });

            $result = $analyzer->analyze(
                $specs,
                $router->getRoutes(),
                $stripPrefixes,
                [
                    'prefix' => $this->nullableStringOption('prefix'),
                    'middleware' => $this->stringListOption('middleware'),
                    'domains' => $this->stringListOption('domain'),
                    'excluded_route_names' => $this->mergedExclusions(
                        'exclude-route',
                        'laravel.route_parity.excluded_route_names',
                    ),
                    'excluded_operation_ids' => $this->mergedExclusions(
                        'exclude-operation',
                        'laravel.route_parity.external_operation_ids',
                    ),
                    'excluded_openapi_paths' => $this->mergedExclusions(
                        'exclude-openapi-path',
                        'laravel.route_parity.external_openapi_paths',
                    ),
                ],
            );
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($format === 'json') {
            try {
                $this->line((string) json_encode(
                    $result,
                    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
                ));
            } catch (JsonException $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }
        } else {
            $this->renderText($result);
        }

        if ($this->option('fail-on-undocumented') &&
            ($result->registeredButUndocumented !== [] || $result->unsupported !== [])) {
            return self::FAILURE;
        }

        if ($this->option('fail-on-unimplemented') && $result->documentedButNotRegistered !== []) {
            return self::FAILURE;
        }

        if ($this->option('fail-on-ambiguous') && $result->ambiguous !== []) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function specNames(): array
    {
        $specs = $this->stringListOption('spec');
        if ($specs === []) {
            $specs = array_values(array_unique($this->configStringList('spec.names')));
        }

        return $specs !== [] ? $specs : [$this->configuredDefaultSpec()];
    }

    /** @return array{string, list<string>} */
    private function loaderConfiguration(Application $application): array
    {
        $basePath = $this->configuredSpecBasePath($application);

        $stripPrefixes = LaravelConfig::get('spec.strip_prefixes', []);
        if (!is_array($stripPrefixes)) {
            throw new InvalidArgumentException('gesso.spec.strip_prefixes must be an array of strings.');
        }

        $normalizedPrefixes = [];
        foreach ($stripPrefixes as $prefix) {
            if (!is_string($prefix) || trim($prefix) === '') {
                throw new InvalidArgumentException(
                    'gesso.spec.strip_prefixes must contain only non-empty strings.',
                );
            }
            $normalizedPrefixes[] = $prefix;
        }

        return [$basePath, $normalizedPrefixes];
    }

    private function nullableStringOption(string $name): ?string
    {
        $value = $this->option($name);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /** @return list<string> */
    private function stringListOption(string $name): array
    {
        $value = $this->option($name);
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn(mixed $entry): string => is_string($entry) ? trim($entry) : '',
            $value,
        ), static fn(string $entry): bool => $entry !== ''));
    }

    /** @return list<string> */
    private function mergedExclusions(string $option, string $configKey): array
    {
        return array_values(array_unique(array_merge(
            $this->configStringList($configKey),
            $this->stringListOption($option),
        )));
    }

    /** @return list<string> */
    private function configStringList(string $configKey): array
    {
        $configured = LaravelConfig::get($configKey, []);
        if (!is_array($configured)) {
            throw new InvalidArgumentException("gesso.{$configKey} must be an array of strings.");
        }

        $normalized = [];
        foreach ($configured as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                throw new InvalidArgumentException("gesso.{$configKey} must contain only non-empty strings.");
            }
            $normalized[] = trim($entry);
        }

        return $normalized;
    }

    private function renderText(RouteParityResult $result): void
    {
        $this->components->info('OpenAPI route parity');
        $this->line('Specs: ' . implode(', ', $result->specs));
        $this->newLine();
        $this->table(
            ['Matched', 'OpenAPI only', 'External', 'Laravel only', 'Ambiguous', 'Unsupported'],
            [[
                count($result->matched),
                count($result->documentedButNotRegistered),
                count($result->externalOperations),
                count($result->registeredButUndocumented),
                count($result->ambiguous),
                count($result->unsupported),
            ]],
        );

        // [property, title, level, headers, entry keys (missing optional keys render as '')]
        $sections = [
            ['documentedButNotRegistered', 'Documented but not registered', 'warn', ['Spec', 'Method', 'OpenAPI path', 'operationId'], ['spec', 'method', 'openapi_path', 'operation_id']],
            ['externalOperations', 'External operations', 'info', ['Spec', 'Method', 'OpenAPI path', 'operationId'], ['spec', 'method', 'openapi_path', 'operation_id']],
            ['registeredButUndocumented', 'Registered but undocumented', 'warn', ['Method', 'Laravel URI', 'Name', 'Domain'], ['method', 'route_uri', 'route_name', 'domain']],
            ['ambiguous', 'Ambiguous routes', 'warn', ['Kind', 'Method', 'Laravel URI', 'Name', 'Domain'], ['kind', 'method', 'route_uri', 'route_name', 'domain']],
            ['unsupported', 'Unsupported route methods', 'warn', ['Method', 'Laravel URI', 'Name', 'Reason'], ['method', 'route_uri', 'route_name', 'reason']],
        ];
        foreach ($sections as [$property, $title, $level, $headers, $keys]) {
            /** @var list<array<string, mixed>> $entries */
            $entries = $result->{$property};
            if ($entries === []) {
                continue;
            }

            $this->components->{$level}($title);
            $this->table($headers, array_map(
                static fn(array $entry): array => array_map(
                    static fn(string $key): string => (string) ($entry[$key] ?? ''),
                    $keys,
                ),
                $entries,
            ));
        }
    }
}
