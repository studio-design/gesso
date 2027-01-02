<?php

declare(strict_types=1);

namespace Studio\Gesso\Config;

use const SORT_STRING;

use Studio\Gesso\PHPUnit\ExtensionParameters;

use function array_filter;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function preg_match;
use function scandir;
use function sort;
use function trim;

/**
 * Maps declared `gesso.php` settings to the string-named inputs the PHPUnit
 * extension, `coverage:merge` and `doctor` parse. Defaults stay with each
 * consumer.
 *
 * @internal Compatibility plumbing, not a configuration API.
 */
final class ConfigurationBridge
{
    /**
     * Internal setting name => [`gesso.php` key, accessor]. The names are the
     * v2 phpunit.xml parameter spellings, which v3 removed as an input
     * ({@see ExtensionParameters} rejects them) but
     * keeps as the internal vocabulary of the extension and the CLI defaults.
     */
    public const PHPUNIT = [
        'spec_base_path' => ['spec.base_path', 'string'],
        'default_spec' => ['spec.default', 'string'],
        'specs' => ['spec.names', 'strings'],
        'strip_prefixes' => ['spec.strip_prefixes', 'strings'],
        'max_errors' => ['validation.max_errors', 'int'],
        'enforce_discriminator' => ['validation.enforce_discriminator', 'bool'],
        'acknowledged_unvalidatable_schemes' => ['validation.acknowledged_unvalidatable_schemes', 'strings'],
        'skip_response_codes' => ['validation.skip_response_codes', 'strings'],
        'skip_request_validation_response_codes' => ['validation.skip_request_validation_response_codes', 'strings'],
        'validation_output' => ['validation.format', 'string'],
        'strict_required' => ['strict.required.run', 'string'],
        'strict_required_per_call' => ['strict.required.per_call', 'string'],
        'strict_additional_properties' => ['strict.additional_properties.run', 'string'],
        'strict_additional_properties_per_call' => ['strict.additional_properties.per_call', 'string'],
        'min_endpoint_coverage' => ['coverage.min_coverage.endpoint', 'number'],
        'min_response_coverage' => ['coverage.min_coverage.response', 'number'],
        'min_sdk_exercise_coverage' => ['coverage.min_coverage.sdk_exercise', 'number'],
        'min_coverage_strict' => ['coverage.min_coverage.strict', 'bool'],
        'output_file' => ['coverage.report_output.markdown', 'string'],
        'json_output' => ['coverage.report_output.json', 'string'],
        'junit_output' => ['coverage.report_output.junit', 'string'],
        'html_output' => ['coverage.report_output.html', 'string'],
        'console_output' => ['coverage.console_report', 'string'],
        'sidecar_dir' => ['coverage.sidecar_dir', 'string'],
        'baseline_file' => ['baseline.violations', 'string'],
        'coverage_baseline_file' => ['baseline.coverage', 'string'],
        'baseline_stale' => ['baseline_stale.violations', 'string'],
        'coverage_baseline_stale' => ['baseline_stale.coverage', 'string'],
        'enum_drift_enabled' => ['enum_drift.enabled', 'bool'],
        'enum_drift_scan_namespaces' => ['enum_drift.scan_namespaces', 'strings'],
        'enum_drift_fail_on_drift' => ['enum_drift.fail_on_drift', 'bool'],
        'default_testsuite_as_full' => ['phpunit.default_testsuite_as_full', 'bool'],
    ];

    /** Settings added in v3, which have no v2 spelling to reuse as their name. */
    public const PHPUNIT_V3 = [
        'spec_cache' => ['spec.cache', 'bool'],
        'spec_cache_dir' => ['spec.cache_dir', 'string'],
        'redact_names' => ['validation.redact_names', 'strings'],
        'fuzz_cache_memory_mb' => ['fuzz.cache_memory_mb', 'int'],
        'schema_cache_kb' => ['validation.schema_cache_kb', 'int'],
        'enum_binding_baseline_file' => ['baseline.enum_bindings', 'string'],
        'enum_binding_baseline_stale' => ['baseline_stale.enum_bindings', 'string'],
        'schema_branches' => ['coverage.schema_branches', 'bool'],
        'min_constrained_response_coverage' => ['coverage.min_coverage.constrained_response', 'number'],
        'spec_digest' => ['coverage.spec_digest', 'bool'],
        'traffic_dir' => ['coverage.traffic_dir', 'string'],
        'test_index' => ['coverage.test_index', 'bool'],
    ];

    /**
     * The declared `gesso.php` settings, by their {@see self::PHPUNIT} or
     * {@see self::PHPUNIT_V3} name.
     *
     * @return array<string, bool|float|int|list<string>|string>
     */
    public static function phpunit(GessoConfig $config): array
    {
        $values = [];
        foreach ([...self::PHPUNIT, ...self::PHPUNIT_V3] as $name => [$key, $accessor]) {
            if (!$config->has($key)) {
                continue;
            }
            $value = match ($accessor) {
                'bool' => $config->bool($key),
                'int' => $config->int($key),
                'number' => $config->number($key),
                'strings' => $config->strings($key),
                default => $config->string($key),
            };
            if ($value !== null) {
                $values[$name] = $value;
            }
        }

        [$names, $default] = self::specSelection($values['specs'] ?? null, $values['default_spec'] ?? null);
        $values['specs'] = $names;
        if ($names === []) {
            unset($values['specs']);
        }
        $values['default_spec'] = $default;
        if ($default === null) {
            unset($values['default_spec']);
        }

        return $values;
    }

    /**
     * `spec.names` and `spec.default` with an omitted one derived from the
     * other. Declared values are returned as they are; the derived name is
     * trimmed, as the PHPUnit extension trims the default assertions use.
     *
     * @return array{list<string>, ?string} names, default
     */
    public static function specSelection(mixed $names, mixed $default): array
    {
        $names = is_array($names)
            ? array_values(array_filter($names, static fn(mixed $name): bool => is_string($name) && $name !== ''))
            : [];
        $default = is_string($default) && trim($default) !== '' ? $default : null;
        if ($names === [] && $default !== null) {
            $names = [trim($default)];
        }

        return [$names, $default ?? (count($names) === 1 ? $names[0] : null)];
    }

    /** Names the documents a "no spec selected" message can point at; `''` without a base path. */
    public static function specDocumentsSentence(?string $basePath): string
    {
        if ($basePath === null) {
            return '';
        }

        $names = [];
        foreach (is_dir($basePath) ? (scandir($basePath) ?: []) : [] as $file) {
            if (preg_match('/^(.+)\.(?:json|yaml|yml)$/', $file, $m) === 1 && is_file($basePath . '/' . $file)) {
                $names[] = $m[1];
            }
        }
        $names = array_unique($names);
        sort($names, SORT_STRING);
        if ($names === []) {
            return "No .json, .yaml or .yml document was found in {$basePath}.";
        }
        $more = count($names) - 10;

        return "Documents in {$basePath}: " . implode(', ', array_slice($names, 0, 10)) . ($more > 0 ? " and {$more} more" : '') . '.';
    }
}
