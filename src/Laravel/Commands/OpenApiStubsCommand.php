<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\Commands;

use const PATHINFO_FILENAME;

use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use RuntimeException;
use Studio\Gesso\Cli\StubsCommand;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\Laravel\LaravelConfig;
use Studio\Gesso\Stubs\StubRenderer;

use function implode;
use function in_array;
use function is_file;
use function is_string;
use function pathinfo;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_replace;
use function trim;

/**
 * Artisan front end for {@see StubsCommand}: identical behaviour, but the spec
 * path comes from `gesso.spec.base_path` + `gesso.spec.default` so a Laravel
 * user does not have to repeat what the published config already states.
 *
 * @internal Registered by GessoServiceProvider. Use the `gesso:stubs` Artisan
 *           command rather than constructing this class directly.
 */
final class OpenApiStubsCommand extends Command
{
    use ReadsSpecConfiguration;

    /** Issue #504: the pre-v3 spelling, accepted through v3 and removed in v4. */
    protected $aliases = ['openapi:stubs'];
    protected $signature = 'gesso:stubs
        {--spec= : Spec name resolved under spec.base_path (gesso.php), or a path to a spec file}
        {--coverage= : Coverage JSON (schema_version 3); only uncovered responses are stubbed}
        {--adapter=laravel : Generated test idiom: phpunit, laravel, symfony or pest}
        {--output-dir= : Directory to write into; defaults to the conventional location for the adapter}
        {--output= : Removed in Gesso 3.0; use --output-dir}
        {--namespace= : Namespace for the generated classes}
        {--base-class= : Test class the generated classes extend}
        {--request-prefix= : Application mount path prepended to generated requests, e.g. /api}
        {--dry-run : Report what would be written without writing it}';
    protected $description = 'Write test stubs for the OpenAPI responses no test covers';

    public function handle(Application $application): int
    {
        LegacyIdentity::warnIfLegacyCommand((string) $this->input->getFirstArgument());

        $adapter = trim((string) $this->option('adapter'));
        if (!in_array($adapter, StubRenderer::ADAPTERS, true)) {
            $this->components->error(sprintf(
                "Unsupported adapter '%s'. Use one of: %s.",
                $adapter,
                implode(', ', StubRenderer::ADAPTERS),
            ));

            return self::INVALID;
        }

        try {
            [$specPath, $specName] = $this->resolveSpec($application);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->components->error(FailureCatalogue::describe($e));

            return self::INVALID;
        }

        $options = [
            // Kept in the signature so the removed spelling gets the usage
            // error that names its replacement, not Symfony's generic one.
            'invalid_options' => $this->option('output') === null ? [] : [ArgvParser::removed('--output', '--output-dir')],
            'spec' => $specPath,
            'spec_name' => $specName,
            'adapter' => $adapter,
            'dry_run' => (bool) $this->option('dry-run'),
        ];
        foreach (['coverage', 'output-dir', 'namespace', 'base-class'] as $option) {
            $value = $this->option($option);
            if (is_string($value) && trim($value) !== '') {
                $options[str_replace('-', '_', $option)] = trim($value);
            }
        }
        $requestPrefix = $this->option('request-prefix');
        if (is_string($requestPrefix)) {
            $options['request_prefix'] = $requestPrefix;
        }
        $write = function (string $message): void {
            $this->line(rtrim($message, "\n"));
        };
        $command = new StubsCommand(
            stdoutWriter: $write,
            stderrWriter: $write,
            invocation: 'php artisan gesso:stubs',
        );

        return $command->run($options);
    }

    /**
     * A `--spec` that looks like a path is used as-is; otherwise it is a spec
     * name resolved against `gesso.spec.base_path`, the way every other
     * Laravel entry point resolves one.
     *
     * @return array{string, string}
     */
    private function resolveSpec(Application $application): array
    {
        $spec = trim((string) $this->option('spec'));
        if ($spec === '') {
            $spec = $this->configuredDefaultSpec();
        }
        $basePath = LaravelConfig::specBasePath($application);

        // A spec name is resolved under spec_base_path first — names carrying a
        // dot (`petstore-3.0`) are common enough that guessing "looks like a
        // filename" from punctuation would misread them as paths.
        if (!str_contains($spec, '/')) {
            foreach (['json', 'yaml', 'yml'] as $extension) {
                $candidate = $basePath . '/' . $spec . '.' . $extension;
                if (is_file($candidate)) {
                    return [$candidate, $spec];
                }
            }
        }

        if (is_file($spec)) {
            return [$spec, pathinfo($spec, PATHINFO_FILENAME)];
        }

        throw new RuntimeException(
            FailureCatalogue::tag('GSO011') . " No spec found for '{$spec}': looked for {$spec}.json / .yaml / .yml under {$basePath}, "
            . 'and for a readable file at that path.',
        );
    }
}
