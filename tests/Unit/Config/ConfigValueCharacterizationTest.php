<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Extension\ParameterCollection;
use ReflectionMethod;
use Studio\Gesso\Config\ConfigurationBridge;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\PHPUnit\ExtensionParameters;
use Studio\Gesso\PHPUnit\OpenApiCoverageExtension;

use function file_put_contents;
use function ini_set;
use function mkdir;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Characterization (#880, design §7.4): how configured values travel
 * `gesso.php` → {@see GessoConfig} → {@see ConfigurationBridge} → the
 * extension's string parameters and `coverage:merge`. Design §5.6 keeps this
 * round trip as it is, so none of these is scheduled to flip; a PR that
 * changes how configured values are normalised (which §9 point 4 does not
 * authorize for 3.0) flips the case it touches and says so.
 */
final class ConfigValueCharacterizationTest extends TestCase
{
    private const FLOAT_THRESHOLD = 50.00000000000001;
    private const BASE_DIR = '/project';
    private ?string $dir = null;
    private false|string $precision = false;

    /** Both threshold casts read `precision`; pin PHP's default so a php.ini cannot move them. */
    protected function setUp(): void
    {
        $this->precision = ini_set('precision', '14');
    }

    protected function tearDown(): void
    {
        if ($this->precision !== false) {
            ini_set('precision', $this->precision);
        }
        if ($this->dir !== null) {
            @unlink($this->dir . '/sub/gesso.php');
            @rmdir($this->dir . '/sub');
            @rmdir($this->dir);
            $this->dir = null;
        }
    }

    #[Test]
    public function a_float_threshold_beyond_14_significant_digits_is_kept_by_the_config_and_the_bridge(): void
    {
        $config = self::config(['coverage' => ['min_coverage' => ['endpoint' => self::FLOAT_THRESHOLD]]]);

        $this->assertSame(self::FLOAT_THRESHOLD, $config->number('coverage.min_coverage.endpoint'));
        $this->assertSame(self::FLOAT_THRESHOLD, ConfigurationBridge::phpunit($config)['min_endpoint_coverage']);
    }

    /**
     * The string round trip casts with `precision` (14), so the extension
     * gates at exactly 50 and a run at 50% passes (design §5.6).
     */
    #[Test]
    public function a_float_threshold_beyond_14_significant_digits_reaches_the_extension_as_50(): void
    {
        $parameters = ExtensionParameters::fromConfig(
            self::config(['coverage' => ['min_coverage' => ['endpoint' => self::FLOAT_THRESHOLD]]]),
        );

        $this->assertSame('50', $parameters->get('min_endpoint_coverage'));
        $this->assertSame(50.0, (new ReflectionMethod(OpenApiCoverageExtension::class, 'resolveThresholdParameter'))
            ->invoke(null, $parameters, 'min_endpoint_coverage', false));
    }

    /**
     * `coverage:merge` keeps the bridge's float in its options but casts it
     * to a string when it resolves the gate, so it also gates at 50. The
     * difference design §11 point 5 names does not reach the verdict.
     */
    #[Test]
    public function a_float_threshold_beyond_14_significant_digits_reaches_coverage_merge_as_50(): void
    {
        $shared = ConfigurationBridge::phpunit(
            self::config(['coverage' => ['min_coverage' => ['endpoint' => self::FLOAT_THRESHOLD]]]),
        );

        $options = (new ReflectionMethod(CoverageMergeCommand::class, 'withSharedDefaults'))->invoke(null, [], $shared);
        $this->assertSame(self::FLOAT_THRESHOLD, $options['min_endpoint_coverage'] ?? null);

        $command = new CoverageMergeCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static fn(string $msg): null => null,
        );
        $this->assertSame(
            ['value' => 50.0, 'fatal' => false],
            (new ReflectionMethod(CoverageMergeCommand::class, 'resolveThreshold'))
                ->invoke($command, 'min_endpoint_coverage', $options['min_endpoint_coverage'], false),
        );
    }

    #[Test]
    public function a_padded_free_string_is_kept_padded_through_the_bridge(): void
    {
        $parameters = ExtensionParameters::fromConfig(self::config(['spec' => ['default' => '  front  ']]));

        $this->assertSame('  front  ', $parameters->get('default_spec'));
    }

    #[Test]
    public function a_padded_enum_value_is_trimmed_and_lower_cased(): void
    {
        $parameters = ExtensionParameters::fromConfig(self::config(['strict' => ['required' => ['run' => '  WARN  ']]]));

        $this->assertSame('warn', $parameters->get('strict_required'));
    }

    #[Test]
    public function padded_numeric_and_boolean_strings_are_trimmed_and_typed(): void
    {
        $config = self::config([
            'validation' => ['max_errors' => '  5  ', 'enforce_discriminator' => '  off  '],
            'coverage' => ['min_coverage' => ['response' => '  50.5  ']],
        ]);

        $this->assertSame(5, $config->int('validation.max_errors'));
        $this->assertFalse($config->bool('validation.enforce_discriminator'));
        $this->assertSame(50.5, $config->number('coverage.min_coverage.response'));
    }

    #[Test]
    public function a_padded_path_is_trimmed_before_it_is_resolved(): void
    {
        $parameters = ExtensionParameters::fromConfig(
            self::config(['coverage' => ['report_output' => ['json' => '  build/coverage.json  ']]]),
        );

        $this->assertSame(self::BASE_DIR . '/build/coverage.json', $parameters->get('json_output'));
    }

    #[Test]
    public function padded_list_entries_are_kept_padded_through_the_bridge(): void
    {
        $parameters = ExtensionParameters::fromConfig(
            self::config(['spec' => ['names' => [' front '], 'strip_prefixes' => [' /api ']]]),
        );

        $this->assertSame([' front '], $parameters->strings('specs'));
        $this->assertSame([' /api '], $parameters->strings('strip_prefixes'));
    }

    #[Test]
    public function an_empty_list_entry_is_fatal_at_its_index(): void
    {
        $this->expectException(InvalidGessoConfigurationException::class);
        $this->expectExceptionMessage('"spec.names[1]" expected a non-empty string.');

        self::config(['spec' => ['names' => ['front', '']]]);
    }

    #[Test]
    public function a_whitespace_only_list_entry_is_fatal_at_its_index(): void
    {
        $this->expectException(InvalidGessoConfigurationException::class);
        $this->expectExceptionMessage('"spec.strip_prefixes[0]" expected a non-empty string.');

        self::config(['spec' => ['strip_prefixes' => ['  ', '/api']]]);
    }

    /** An explicit `[]` is declared, so it reaches the extension rather than its default. */
    #[Test]
    public function an_empty_list_is_declared_and_reaches_the_extension(): void
    {
        $parameters = ExtensionParameters::fromConfig(self::config(['validation' => ['skip_response_codes' => []]]));

        $this->assertTrue($parameters->has('skip_response_codes'));
        $this->assertSame([], $parameters->strings('skip_response_codes'));
    }

    #[Test]
    public function relative_paths_resolve_against_the_config_directory_without_normalisation(): void
    {
        $config = self::config([
            'spec' => ['base_path' => '../specs'],
            'coverage' => ['sidecar_dir' => './build/sidecars'],
        ]);

        $this->assertSame(self::BASE_DIR . '/../specs', $config->string('spec.base_path'));
        $this->assertSame(self::BASE_DIR . '/./build/sidecars', $config->string('coverage.sidecar_dir'));
    }

    /**
     * A relative `config` parameter is trimmed and joined to the directory
     * PHPUnit runs from; the file's own paths then resolve against the
     * file's real directory.
     */
    #[Test]
    public function a_relative_config_parameter_resolves_against_the_run_directory(): void
    {
        $this->dir = sys_get_temp_dir() . '/gesso-config-values-' . uniqid();
        mkdir($this->dir . '/sub', 0o777, true);
        file_put_contents($this->dir . '/sub/gesso.php', "<?php return ['coverage' => ['sidecar_dir' => 'sidecars']];\n");

        $parameters = ExtensionParameters::load(ParameterCollection::fromArray(['config' => '  sub/gesso.php  ']), $this->dir);

        $this->assertSame(realpath($this->dir . '/sub') . '/sidecars', $parameters->get('sidecar_dir'));
    }

    /** @param array<string, mixed> $raw */
    private static function config(array $raw): GessoConfig
    {
        return GessoConfig::fromArray($raw, self::BASE_DIR);
    }
}
