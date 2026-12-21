<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\Commands;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Studio\Gesso\Internal\RuleParity\RuleParityResult;
use Studio\Gesso\Laravel\Rules\LaravelRuleParityAnalyzer;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_map;
use function array_values;
use function count;
use function implode;
use function in_array;
use function json_encode;
use function trim;

/**
 * @internal Registered by GessoServiceProvider. Use the `gesso:rules`
 *           Artisan command rather than constructing this class directly.
 */
final class GessoRulesCommand extends Command
{
    use ReadsSpecConfiguration;
    protected $signature = 'gesso:rules
        {--spec=* : Spec name to compare; repeat for multiple specs}
        {--prefix= : Only include Laravel routes under this URI prefix}
        {--middleware=* : Only include routes using all of these middleware names}
        {--domain=* : Only include routes registered for these exact domains}
        {--exclude-route=* : Exclude route names; * wildcards are supported}
        {--format=text : Output format: text or json}';
    protected $description = 'Compare FormRequest validation rules with OpenAPI request schemas';

    public function handle(Application $application, Router $router, LaravelRuleParityAnalyzer $analyzer): int
    {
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
            $result = $analyzer->analyze($specs, array_values($router->getRoutes()->getRoutes()), $stripPrefixes, [
                'prefix' => $this->nullableStringOption('prefix'),
                'middleware' => $this->stringListOption('middleware'),
                'domains' => $this->stringListOption('domain'),
                'excluded_route_names' => $this->mergedExclusions('exclude-route', 'laravel.route_parity.excluded_route_names'),
            ]);
            $json = $format === 'json'
                ? json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                : null;
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $json !== null ? $this->output->writeln($json, OutputInterface::OUTPUT_RAW) : $this->renderText($result);

        return $result->mismatches === [] ? self::SUCCESS : self::FAILURE;
    }

    private function renderText(RuleParityResult $result): void
    {
        $this->components->info('FormRequest rules and OpenAPI request schemas');
        $this->line('Specs: ' . implode(', ', $result->specs));
        $this->newLine();
        $this->table(['Operations', 'Compared', 'Mismatches', 'Not analysed'], [[
            $result->operations,
            $result->compared,
            count($result->mismatches),
            count($result->unanalysed),
        ]]);

        if ($result->mismatches !== []) {
            $this->components->warn('Mismatches');
            $this->table(['Operation', 'Field', 'Keyword', 'Rule', 'Schema', 'Direction'], array_map(static fn(array $m): array => [
                $m['method'] . ' ' . $m['openapi_path'],
                $m['location'] . ' ' . $m['field'],
                $m['keyword'],
                OutputFormatter::escape($m['rule'] ?? '-'),
                OutputFormatter::escape($m['schema'] ?? '-'),
                $m['direction'],
            ], $result->mismatches));
        }
        if ($result->unanalysed !== []) {
            $this->components->warn('Not analysed');
            $this->table(['Operation', 'Field', 'Rule', 'Reason', 'Detail'], array_map(static fn(array $u): array => [
                $u['method'] . ' ' . $u['openapi_path'],
                $u['field'] ?? '-',
                OutputFormatter::escape($u['rule'] ?? '-'),
                $u['reason'],
                OutputFormatter::escape($u['detail'] ?? ''),
            ], $result->unanalysed));
        }
    }
}
