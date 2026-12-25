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
use RuntimeException;
use Studio\Gesso\Baseline\BaselineFileFormat;
use Studio\Gesso\Baseline\BaselineGrowth;
use Studio\Gesso\Baseline\BaselineStaleMode;
use Studio\Gesso\Baseline\RuleBaselineFile;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\RuleParity\RuleParityResult;
use Studio\Gesso\Internal\SpecPath;
use Studio\Gesso\Laravel\LaravelConfig;
use Studio\Gesso\Laravel\Rules\LaravelRuleParityAnalyzer;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_string;
use function json_encode;
use function sprintf;
use function trim;

/**
 * @internal Registered by GessoServiceProvider. Use the `gesso:rules`
 *           Artisan command rather than constructing this class directly.
 *
 * @phpstan-import-type RuleBaselineEntry from RuleBaselineFile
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
    protected $description = 'Compare FormRequest validation rules with OpenAPI request schemas (experimental)';

    public function handle(Application $application, Router $router, LaravelRuleParityAnalyzer $analyzer): int
    {
        $format = trim((string) $this->option('format'));
        if (!in_array($format, ['text', 'json'], true)) {
            $this->components->error("Unsupported format '{$format}'. Use text or json.");

            return self::INVALID;
        }
        $partial = false;
        foreach (['spec', 'prefix', 'middleware', 'domain', 'exclude-route'] as $option) {
            $partial = $partial || !in_array($this->option($option), [null, '', []], true);
        }
        $generate = BaselineFileFormat::generationRequested();
        if ($generate && $partial) {
            $this->components->error('GESSO_BASELINE_GENERATE writes the whole rule baseline. Run it without --spec and the route filters.');

            return self::INVALID;
        }

        try {
            $baselinePath = $this->baselinePath($application);
            if ($generate && $baselinePath === null) {
                throw new InvalidGessoConfigurationException("GESSO_BASELINE_GENERATE requires baseline.rules. Set 'baseline' => ['rules' => 'gesso-rule-baseline.json'] in gesso.php.");
            }
            $staleMode = $this->staleMode();
            // Read first: a broken file is reported before rules() runs.
            $baseline = $baselinePath === null || $generate ? [] : $this->readBaseline($baselinePath);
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
            if ($generate && $baselinePath !== null) {
                $baseline = RuleBaselineFile::index($result->mismatches);
                $agentWarning = BaselineGrowth::agentRuleWarning($baselinePath, $baseline);

                try {
                    RuleBaselineFile::write($baselinePath, array_values($baseline));
                } catch (RuntimeException $e) {
                    throw new InvalidGessoConfigurationException($e->getMessage(), 'GSO010', $e);
                }
                Diagnostics::stderr(sprintf("[Gesso] Rule baseline written: %d mismatch(es) → %s\n", count($baseline), $baselinePath) . $agentWarning);
            }
            $result = $result->withBaseline($baseline, !$partial && $staleMode !== BaselineStaleMode::Off);
            $json = $format === 'json'
                ? json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                : null;
        } catch (Throwable $e) {
            $this->components->error(FailureCatalogue::describe($e));

            return self::FAILURE;
        }

        $json !== null ? $this->output->writeln($json, OutputInterface::OUTPUT_RAW) : $this->renderText($result);

        return $result->newMismatches() > 0 || ($staleMode === BaselineStaleMode::Fail && $result->staleBaseline !== []) ? self::FAILURE : self::SUCCESS;
    }

    private function baselinePath(Application $application): ?string
    {
        $path = $this->configuredPath($application, 'rules');
        foreach ($path === null ? [] : ['violations', 'coverage', 'enum_bindings'] as $other) {
            if ($this->configuredPath($application, $other) === $path) {
                throw new InvalidGessoConfigurationException("baseline.rules and baseline.{$other} both point at {$path}. Each baseline needs its own file; change one of them in gesso.php.");
            }
        }

        return $path;
    }

    private function configuredPath(Application $application, string $baseline): ?string
    {
        $path = LaravelConfig::get('baseline.' . $baseline);
        if ($path === null) {
            return null;
        }
        if (!is_string($path) || trim($path) === '') {
            throw new InvalidGessoConfigurationException("gesso.baseline.{$baseline} must be a non-empty file path or null.");
        }

        return SpecPath::isAbsolute($path) ? $path : $application->basePath($path);
    }

    private function staleMode(): BaselineStaleMode
    {
        $mode = LaravelConfig::get('baseline_stale.rules', 'note');

        return (is_string($mode) ? BaselineStaleMode::tryFrom($mode) : null)
            ?? throw new InvalidGessoConfigurationException('gesso.baseline_stale.rules must be off, note or fail.');
    }

    /** @return array<string, RuleBaselineEntry> */
    private function readBaseline(string $path): array
    {
        try {
            return RuleBaselineFile::read($path);
        } catch (InvalidArgumentException $e) {
            throw new InvalidGessoConfigurationException(
                "baseline.rules could not be loaded: {$e->getMessage()} Generate it with `GESSO_BASELINE_GENERATE=1 php artisan gesso:rules`, fix the path, or remove baseline.rules from gesso.php.",
                'GSO010',
                $e,
            );
        }
    }

    private function renderText(RuleParityResult $result): void
    {
        $this->components->info('FormRequest rules and OpenAPI request schemas');
        $this->line('Specs: ' . implode(', ', $result->specs));
        $this->newLine();
        $this->table(['Operations', 'Compared', 'New mismatches', 'Baselined', 'Stale baseline', 'Not analysed'], [[
            $result->operations,
            $result->compared,
            $result->newMismatches(),
            count($result->mismatches) - $result->newMismatches(),
            count($result->staleBaseline),
            count($result->unanalysed),
        ]]);

        // As with the other baselines, what is accepted is counted, not listed.
        $new = array_values(array_filter($result->mismatches, static fn(array $m): bool => !$m['baselined']));
        if ($new !== []) {
            $this->components->warn('Mismatches ' . FailureCatalogue::tag('GSO621'));
            $this->table(['Operation', 'Field', 'Keyword', 'Rule', 'Schema', 'Direction'], array_map(static fn(array $m): array => [
                $m['method'] . ' ' . $m['openapi_path'],
                $m['location'] . ' ' . $m['field'],
                $m['keyword'],
                OutputFormatter::escape($m['rule'] ?? '-'),
                OutputFormatter::escape($m['schema'] ?? '-'),
                $m['direction'],
            ], $new));
        }
        if ($result->staleBaseline !== []) {
            $this->components->warn('Stale baseline entries ' . FailureCatalogue::tag('GSO420') . ': no longer reported, remove them');
            $this->table(['Spec', 'Operation', 'Field', 'Keyword'], array_map(static fn(array $s): array => [
                $s['spec'],
                $s['method'] . ' ' . $s['openapi_path'],
                $s['location'] . ' ' . $s['field'],
                $s['keyword'],
            ], $result->staleBaseline));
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
