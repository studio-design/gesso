<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\Commands;

use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Studio\Gesso\Config\ConfigurationBridge;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Internal\SpecPath;
use Studio\Gesso\Laravel\LaravelConfig;

use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function is_array;
use function is_string;
use function trim;

/** @internal The spec configuration and option readers the Artisan commands share. */
trait ReadsSpecConfiguration
{
    private function configuredDefaultSpec(): string
    {
        $defaultSpec = ConfigurationBridge::specSelection(LaravelConfig::get('spec.names'), LaravelConfig::get('spec.default'))[1];
        if ($defaultSpec === null) {
            throw new InvalidArgumentException('No OpenAPI spec selected. Pass --spec or set spec.default in gesso.php. '
                . ConfigurationBridge::specDocumentsSentence($this->configuredSpecBasePath($this->laravel)));
        }

        return trim($defaultSpec);
    }

    /**
     * Absolute paths (POSIX, UNC, drive letter) are used as-is; others resolve
     * under the application. Unset, it is the application's `openapi/`.
     */
    private function configuredSpecBasePath(Application $application): string
    {
        $basePath = LaravelConfig::get('spec.base_path') ?? 'openapi';
        if (!is_string($basePath) || trim($basePath) === '') {
            throw new InvalidGessoConfigurationException('gesso.spec.base_path must be a non-empty directory path.');
        }
        $basePath = trim($basePath);

        return SpecPath::isAbsolute($basePath) ? $basePath : $application->basePath($basePath);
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
            throw new InvalidGessoConfigurationException('gesso.spec.strip_prefixes must be an array of strings.');
        }

        $normalizedPrefixes = [];
        foreach ($stripPrefixes as $prefix) {
            if (!is_string($prefix) || trim($prefix) === '') {
                throw new InvalidGessoConfigurationException(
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
            throw new InvalidGessoConfigurationException("gesso.{$configKey} must be an array of strings.");
        }

        $normalized = [];
        foreach ($configured as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                throw new InvalidGessoConfigurationException("gesso.{$configKey} must contain only non-empty strings.");
            }
            $normalized[] = trim($entry);
        }

        return $normalized;
    }
}
