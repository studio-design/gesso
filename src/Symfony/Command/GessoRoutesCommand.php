<?php

declare(strict_types=1);

namespace Studio\Gesso\Symfony\Command;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

use InvalidArgumentException;
use Studio\Gesso\Config\ConfigurationBridge;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\RouteParity\RouteParityAnalyzer;
use Studio\Gesso\Internal\RouteParity\RouteParityResult;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Symfony\RouteParity\SymfonyRouteInputs;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Routing\RouterInterface;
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
use function is_file;
use function is_string;
use function json_encode;
use function trim;

/**
 * The Symfony counterpart of the Laravel `gesso:routes` Artisan command:
 * same options (but `--host` for `--domain`, and no `--middleware`), exit
 * codes and JSON document.
 *
 * @internal Registered by GessoBundle. Run `bin/console gesso:routes`
 *           rather than constructing this class directly.
 */
#[AsCommand(name: 'gesso:routes', description: 'Compare registered Symfony routes with OpenAPI operations')]
final class GessoRoutesCommand extends Command
{
    public function __construct(
        private readonly RouterInterface $router,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('spec', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Spec name to compare; repeat for multiple specs')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'gesso.php to read (default: <project_dir>/gesso.php)')
            ->addOption('prefix', null, InputOption::VALUE_REQUIRED, 'Only include Symfony routes under this path prefix')
            ->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only include routes registered for these exact hosts')
            ->addOption('exclude-route', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exclude route names; * wildcards are supported')
            ->addOption('exclude-operation', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Classify unmatched operationIds as external; * wildcards are supported')
            ->addOption('exclude-openapi-path', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Classify unmatched OpenAPI paths as external; * wildcards are supported')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text')
            ->addOption('fail-on-undocumented', null, InputOption::VALUE_NONE, 'Fail when a Symfony route is absent from OpenAPI')
            ->addOption('fail-on-unimplemented', null, InputOption::VALUE_NONE, 'Fail when an OpenAPI operation has no Symfony route')
            ->addOption('fail-on-ambiguous', null, InputOption::VALUE_NONE, 'Fail when a Symfony route cannot be matched to exactly one OpenAPI operation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $format = trim((string) $input->getOption('format'));
        if (!in_array($format, ['text', 'json'], true)) {
            $io->error("Unsupported format '{$format}'. Use text or json.");

            return self::INVALID;
        }

        try {
            $config = $this->config($input);
            YamlDocumentCache::useConfig($config);
            $specNames = $this->specNames($input, $config);
            $basePath = $config->string('spec.base_path') ?? $this->projectDir . '/openapi';
            $stripPrefixes = $config->strings('spec.strip_prefixes');
            $specs = OpenApiSpecLoader::using(static function () use ($basePath, $stripPrefixes, $specNames): array {
                OpenApiSpecLoader::configure($basePath, $stripPrefixes);

                $specs = [];
                foreach ($specNames as $specName) {
                    $specs[$specName] = OpenApiSpecLoader::load($specName);
                }

                return $specs;
            });

            $result = (new RouteParityAnalyzer())->analyze(
                $specs,
                SymfonyRouteInputs::from($this->router->getRouteCollection()),
                $stripPrefixes,
                [
                    'prefix' => $this->nullableStringOption($input, 'prefix'),
                    'domains' => $this->stringListOption($input, 'host'),
                    'excluded_route_names' => $this->mergedExclusions($input, $config, 'exclude-route', 'excluded_route_names'),
                    'excluded_operation_ids' => $this->mergedExclusions($input, $config, 'exclude-operation', 'external_operation_ids'),
                    'excluded_openapi_paths' => $this->mergedExclusions($input, $config, 'exclude-openapi-path', 'external_openapi_paths'),
                ],
            );

            if ($format === 'json') {
                $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            } else {
                $this->renderText($io, $result);
            }
        } catch (Throwable $e) {
            $io->error(FailureCatalogue::describe($e));

            return self::FAILURE;
        }

        return $result->failsGate(
            (bool) $input->getOption('fail-on-undocumented'),
            (bool) $input->getOption('fail-on-unimplemented'),
            (bool) $input->getOption('fail-on-ambiguous'),
        ) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * An explicit `--config` that is missing fails; an absent project
     * `gesso.php` means documented defaults.
     */
    private function config(InputInterface $input): GessoConfig
    {
        $explicit = $this->nullableStringOption($input, 'config');
        if ($explicit !== null) {
            return GessoConfig::load($explicit);
        }

        $path = $this->projectDir . '/' . GessoConfig::FILENAME;

        return is_file($path) ? GessoConfig::load($path) : GessoConfig::unconfigured($this->projectDir);
    }

    /** @return list<string> */
    private function specNames(InputInterface $input, GessoConfig $config): array
    {
        $specs = $this->stringListOption($input, 'spec');
        if ($specs === []) {
            $specs = array_values(array_unique($config->strings('spec.names')));
        }
        if ($specs !== []) {
            return $specs;
        }

        $default = trim((string) $config->string('spec.default'));
        if ($default === '') {
            $basePath = $config->string('spec.base_path');

            throw new InvalidArgumentException('No OpenAPI spec selected. Pass --spec or set spec.default in gesso.php. '
                . ConfigurationBridge::specDocumentsSentence($basePath ?? $this->projectDir . '/openapi')
                . ($basePath === null ? ' ' . GessoConfig::rootSpecSentence($this->projectDir) : ''));
        }

        return [$default];
    }

    private function nullableStringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /** @return list<string> */
    private function stringListOption(InputInterface $input, string $name): array
    {
        $value = $input->getOption($name);
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn(mixed $entry): string => is_string($entry) ? trim($entry) : '',
            $value,
        ), static fn(string $entry): bool => $entry !== ''));
    }

    /** @return list<string> */
    private function mergedExclusions(InputInterface $input, GessoConfig $config, string $option, string $configLeaf): array
    {
        return array_values(array_unique(array_merge(
            array_map(trim(...), $config->strings('symfony.route_parity.' . $configLeaf)),
            $this->stringListOption($input, $option),
        )));
    }

    private function renderText(SymfonyStyle $io, RouteParityResult $result): void
    {
        $io->title('OpenAPI route parity');
        $io->writeln('Specs: ' . implode(', ', $result->specs));
        $io->newLine();
        $io->table(
            ['Matched', 'OpenAPI only', 'External', 'Symfony only', 'Ambiguous', 'Unsupported'],
            [[
                count($result->matched),
                count($result->documentedButNotRegistered),
                count($result->externalOperations),
                count($result->registeredButUndocumented),
                count($result->ambiguous),
                count($result->unsupported),
            ]],
        );

        // [property, title, warns, headers, entry keys]
        $sections = [
            ['documentedButNotRegistered', 'Documented but not registered', true, ['Spec', 'Method', 'OpenAPI path', 'operationId'], ['spec', 'method', 'openapi_path', 'operation_id']],
            ['externalOperations', 'External operations', false, ['Spec', 'Method', 'OpenAPI path', 'operationId'], ['spec', 'method', 'openapi_path', 'operation_id']],
            ['registeredButUndocumented', 'Registered but undocumented', true, ['Method', 'Symfony path', 'Name', 'Host'], ['method', 'route_uri', 'route_name', 'domain']],
            ['ambiguous', 'Ambiguous routes', true, ['Kind', 'Method', 'Symfony path', 'Name', 'Host'], ['kind', 'method', 'route_uri', 'route_name', 'domain']],
            ['unsupported', 'Unsupported route methods', true, ['Method', 'Symfony path', 'Name', 'Reason'], ['method', 'route_uri', 'route_name', 'reason']],
        ];
        foreach ($sections as [$property, $title, $warns, $headers, $keys]) {
            /** @var list<array<string, mixed>> $entries */
            $entries = $result->{$property};
            if ($entries === []) {
                continue;
            }

            $title = RouteParityResult::heading($property, $title);
            $warns ? $io->warning($title) : $io->note($title);
            $io->table($headers, array_map(
                static fn(array $entry): array => array_map(
                    static fn(string $key): string => (string) ($entry[$key] ?? ''),
                    $keys,
                ),
                $entries,
            ));
        }
    }
}
