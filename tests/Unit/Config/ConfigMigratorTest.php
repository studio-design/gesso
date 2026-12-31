<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Config;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\StubsCommand;
use Studio\Gesso\Config\ConfigMigrator;
use Studio\Gesso\Config\ConfigurationBridge;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Coverage\CoverageMergeCommand;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\Laravel\LaravelConfig;
use Studio\Gesso\PHPUnit\ExtensionParameters;

use function array_column;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function htmlspecialchars;
use function implode;
use function is_dir;
use function json_decode;
use function ksort;
use function mkdir;
use function rmdir;
use function scandir;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

final class ConfigMigratorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gesso-config-migrate-' . uniqid('', true);
        mkdir($this->dir . '/config', 0o777, true);
    }

    protected function tearDown(): void
    {
        self::remove($this->dir);
    }

    /**
     * The migrator reads the tables the runtime rejects with; together they
     * must name every v3 removal the ledger lists, with the same replacement.
     */
    #[Test]
    public function the_runtime_tables_cover_every_removed_v3_spelling(): void
    {
        $ledger = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/compatibility/v3-renames.json'), true, 512, JSON_THROW_ON_ERROR);

        $expected = [];
        foreach ($ledger['renames'] as $old => $entry) {
            if ($entry['channel'] !== 'unchanged-spelling') {
                $expected[$entry['surface'] . ' ' . $old] = $entry['replacement'];
            }
        }

        $actual = [];
        foreach (ConfigurationBridge::PHPUNIT as $name => [$key]) {
            $actual['config-key ' . $name] = $key;
        }
        foreach (LaravelConfig::REMOVED as $name => $key) {
            $actual['config-key ' . $name] = $key;
        }
        foreach (ExtensionParameters::REMOVED_WITHOUT_SUCCESSOR as $name => $_) {
            $actual['config-key ' . $name] = 'none';
        }
        foreach ([...CoverageMergeCommand::REMOVED_FLAGS, ...CoverageMergeCommand::REMOVED_BARE_MODES, ...StubsCommand::REMOVED_FLAGS] as $name => $flag) {
            $actual['cli-flag --' . str_replace('_', '-', $name)] = $flag;
        }
        foreach (LegacyIdentity::ENV_NAMES as $old => $new) {
            $actual['env-var ' . $old] = $new;
        }
        foreach (LegacyIdentity::COMMAND_NAMES as $old => $new) {
            $actual['artisan-command ' . $old] = $new;
        }

        $normalise = static fn(array $map): array => array_map(ConfigMigrator::normaliseKey(...), $map);
        $expected = $normalise($expected);
        $actual = $normalise($actual);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * Every v2 phpunit.xml parameter becomes a gesso.php key the runtime
     * accepts and reads back as the same setting.
     */
    #[Test]
    public function every_phpunit_parameter_migrates_to_a_valid_gesso_php(): void
    {
        $samples = [
            'string' => 'value',
            'strings' => 'a, b',
            'int' => '7',
            'number' => '80.5',
            'bool' => 'on',
        ];
        $specific = [
            'validation_output' => 'json',
            'strict_required' => 'warn',
            'strict_required_per_call' => 'warn',
            'strict_additional_properties' => 'fail',
            'strict_additional_properties_per_call' => 'warn',
            'console_output' => 'all',
            'baseline_stale' => 'fail',
            'coverage_baseline_stale' => 'off',
            'skip_response_codes' => '5\d\d,429',
            'skip_request_validation_response_codes' => '422',
            'enforce_discriminator' => 'off',
            'enum_drift_fail_on_drift' => 'no',
        ];
        $parameters = '';
        foreach (ConfigurationBridge::PHPUNIT as $name => [, $type]) {
            $value = $specific[$name] ?? $samples[$type];
            $parameters .= '<parameter name="' . $name . '" value="' . htmlspecialchars($value) . "\"/>\n";
        }
        file_put_contents($this->dir . '/phpunit.xml', <<<XML
            <?xml version="1.0"?>
            <phpunit><extensions><bootstrap class="Studio\\Gesso\\PHPUnit\\OpenApiCoverageExtension">
            {$parameters}</bootstrap></extensions></phpunit>
            XML);

        $result = ConfigMigrator::scan($this->dir);

        $this->assertNotNull($result['config']);
        $this->assertNotContains('invalid-value', array_column($result['findings'], 'category'));
        $this->assertCount(count(ConfigurationBridge::PHPUNIT), $result['findings']);
        $config = self::evaluate(ConfigMigrator::render($result['config']), $this->dir);
        $settings = ConfigurationBridge::phpunit(GessoConfig::fromArray($config, $this->dir));
        $this->assertSame(array_keys(ConfigurationBridge::PHPUNIT), array_keys($settings));
        $this->assertFalse($settings['enforce_discriminator'], "'off' is false, as the word says");
        $this->assertSame(['a', 'b'], $settings['specs']);
        $this->assertSame(['5\d\d', '429'], $settings['skip_response_codes']);
        $this->assertSame(7, $settings['max_errors']);
        $this->assertSame(80.5, $settings['min_endpoint_coverage']);
        $this->assertSame('fail', $settings['baseline_stale']);
    }

    #[Test]
    public function every_laravel_flat_key_migrates_and_defaults_are_dropped(): void
    {
        file_put_contents($this->dir . '/config/gesso.php', '<?php return ' . var_export([
            'spec_base_path' => 'openapi',
            'default_spec' => 'front',
            'specs' => ['front'],
            'strip_prefixes' => ['/api'],
            'max_errors' => 20,
            'enforce_discriminator' => false,
            'acknowledged_unvalidatable_schemes' => ['oauth'],
            'skip_response_codes' => ['5\d\d'],
            'skip_request_validation_response_codes' => ['400'],
            'auto_assert' => true,
            'auto_validate_request' => true,
            'auto_inject_dummy_credentials' => true,
            'auto_inject_dummy_bearer' => true,
            'route_parity' => ['excluded_route_names' => ['horizon.*'], 'external_openapi_paths' => []],
        ], true) . ';');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertCount(count(LaravelConfig::REMOVED) + 1, $result['findings']);
        $this->assertSame([
            'spec' => ['base_path' => 'openapi', 'default' => 'front', 'names' => ['front'], 'strip_prefixes' => ['/api']],
            'validation' => [
                'enforce_discriminator' => false,
                'acknowledged_unvalidatable_schemes' => ['oauth'],
                // The v2 default, which v3 changed, is kept.
                'skip_response_codes' => ['5\d\d'],
                'skip_request_validation_response_codes' => ['400'],
            ],
            'laravel' => [
                'auto_assert' => true,
                'auto_validate_request' => true,
                // `true` already covered Bearer in v2, so it wins over the narrower flag.
                'auto_inject_dummy_credentials' => true,
                'route_parity' => ['excluded_route_names' => ['horizon.*']],
            ],
        ], $result['config']);
    }

    /**
     * 2.11 and later read the `gesso.php` key paths of config/gesso.php before
     * its flat keys, and both before the root file.
     */
    #[Test]
    public function nested_laravel_keys_win_over_flat_keys_and_gesso_php(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['spec' => ['base_path' => 'openapi'], 'laravel' => ['auto_assert' => true]];");
        file_put_contents($this->dir . '/config/gesso.php', '<?php return ' . var_export([
            'max_errors' => 7,
            'auto_validate_request' => true,
            'spec' => ['base_path' => '', 'default' => 'front'],
            'laravel' => ['auto_assert' => false],
            'validation' => ['max_errors' => 5, 'skip_response_codes' => [], 'enforce_discriminator' => null],
        ], true) . ';');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame([
            'spec' => ['base_path' => 'openapi', 'default' => 'front'],
            'validation' => ['max_errors' => 5, 'skip_response_codes' => []],
            // v2 sent no credentials of its own, and request validation is on.
            'laravel' => ['auto_assert' => false, 'auto_validate_request' => true, 'auto_inject_dummy_credentials' => false],
        ], $result['config']);
        $this->assertSame('laravel.auto_assert: config/gesso.php overrides the value from gesso.php (false replaces true).', $result['warnings'][0]);
        $this->assertStringStartsWith('laravel.auto_assert: in Gesso 3.0 ValidatesOpenApiSchema validates every request and response by default', $result['warnings'][1]);
        $this->assertCount(2, $result['warnings']);
    }

    /** The guide says to delete the file, so a name that never was a flat key counts too. */
    #[Test]
    public function a_laravel_config_with_only_nested_keys_is_migrated(): void
    {
        file_put_contents($this->dir . '/config/gesso.php', "<?php return ['validation' => ['redact_names' => ['ssn']]];");

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['ssn'], $result['config']['validation']['redact_names'] ?? null);
        $this->assertSame(['config/gesso.php'], array_column($result['findings'], 'file'));
    }

    #[Test]
    public function an_empty_laravel_config_is_nothing_to_migrate(): void
    {
        file_put_contents($this->dir . '/config/gesso.php', '<?php return [];');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertNull($result['config']);
        $this->assertSame([], $result['findings']);
    }

    /**
     * A test's override throws at runtime only when that test runs, and a read
     * silently returns null (#794); both are found in the PHP sources.
     */
    #[Test]
    public function flat_laravel_keys_in_php_code_are_findings(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['spec' => ['default' => 'front']];");
        mkdir($this->dir . '/tests/Feature', 0o777, true);
        mkdir($this->dir . '/app');
        file_put_contents($this->dir . '/tests/Feature/ApiTest.php', <<<'PHP'
            <?php
            config()->set('gesso.skip_response_codes', []);
            $base = config("gesso.spec_base_path") . Config::get('gesso.spec.base_path');
            Config::set(['gesso.auto_assert' => false, 'gesso.route_parity.excluded_route_names' => []]);
            // was config('gesso.default_spec'); 'see gesso.max_errors' is prose
            PHP);
        file_put_contents($this->dir . '/app/Helper.php', "<?php\nreturn config('gesso.auto_inject_dummy_bearer');\n");

        $result = ConfigMigrator::scan($this->dir);

        $this->assertNull($result['config']);
        $this->assertSame([
            ['app/Helper.php', 2, "use gesso.laravel.auto_inject_dummy_credentials: 'bearer' where this was true"],
            ['tests/Feature/ApiTest.php', 2, 'use gesso.validation.skip_response_codes'],
            ['tests/Feature/ApiTest.php', 3, 'use gesso.spec.base_path'],
            ['tests/Feature/ApiTest.php', 4, 'use gesso.laravel.auto_assert'],
            ['tests/Feature/ApiTest.php', 4, 'use gesso.laravel.route_parity.excluded_route_names'],
        ], array_map(static fn(array $f): array => [$f['file'], $f['line'], $f['action']], $result['findings']));
        $this->assertSame(['laravel-config'], array_values(array_unique(array_column($result['findings'], 'category'))));
    }

    #[Test]
    public function a_legacy_value_overrides_an_existing_gesso_php_with_a_warning(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['spec' => ['default' => 'admin', 'base_path' => 'specs']];");
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="default_spec" value="front"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertTrue($result['existing']);
        $this->assertSame(['spec' => ['base_path' => 'specs', 'default' => 'front', 'names' => ['front']], 'validation' => ['skip_response_codes' => ['5\d\d']]], $result['config']);
        $this->assertStringContainsString('spec.default: phpunit.xml overrides the value from gesso.php', $result['warnings'][0]);
    }

    #[Test]
    public function a_v2_source_keeps_the_5xx_skip(): void
    {
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="default_spec" value="front"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['spec' => ['default' => 'front', 'names' => ['front']], 'validation' => ['skip_response_codes' => ['5\d\d']]], $result['config']);
        $this->assertStringContainsString("validation.skip_response_codes: Gesso 3.0 validates 5xx responses by default; the proposal keeps the v2 value ['5\\d\\d']", implode("\n", $result['warnings']));
    }

    /** The published v2 file spells the default through the constant, whose value v3 changed. */
    #[Test]
    public function a_published_v2_laravel_config_keeps_the_5xx_skip(): void
    {
        file_put_contents($this->dir . '/config/gesso.php', <<<'PHP'
            <?php
            use Studio\Gesso\OpenApiResponseValidator;

            return [
                'default_spec' => 'front',
                // 'skip_response_codes' => [],
                'skip_response_codes' => OpenApiResponseValidator::DEFAULT_SKIP_RESPONSE_CODES,
            ];
            PHP);

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['5\d\d'], $result['config']['validation']['skip_response_codes'] ?? null);
    }

    /** The trait validated nothing in v2 until a switch was set. */
    #[Test]
    #[TestWith(['{"require": {"laravel/framework": "^13.0"}}'])]
    #[TestWith(['{"require-dev": {"orchestra/testbench": "^11.0"}}'])]
    public function a_v2_laravel_project_keeps_automatic_validation_off(string $composer): void
    {
        file_put_contents($this->dir . '/composer.json', $composer);
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="specs" value="front"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        // The credentials too: an explicit request assertion fills them in with the switches off.
        $this->assertSame(
            ['auto_assert' => false, 'auto_validate_request' => false, 'auto_inject_dummy_credentials' => false],
            $result['config']['laravel'] ?? null,
        );
        $this->assertStringContainsString('laravel.auto_assert, laravel.auto_validate_request: in Gesso 3.0', implode("\n", $result['warnings']));
    }

    /** The other package's trait validated both sides, and the proposal replaces it. */
    #[Test]
    public function a_v2_project_leaving_a_validating_trait_keeps_validating(): void
    {
        file_put_contents($this->dir . '/composer.json', '{"require-dev": {"kirschbaum-development/laravel-openapi-validator": "^3.0"}}');
        file_put_contents($this->dir . '/config/gesso.php', "<?php return ['default_spec' => 'front'];");

        $this->assertSame(
            ['auto_assert' => true, 'auto_validate_request' => true, 'auto_inject_dummy_credentials' => false],
            ConfigMigrator::scan($this->dir)['config']['laravel'] ?? null,
        );
    }

    /** v2 let the published Laravel config win over gesso.php, so its default must too. */
    #[Test]
    public function a_published_v2_default_overrides_gesso_php(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['validation' => ['skip_response_codes' => []]];");
        file_put_contents($this->dir . '/config/gesso.php', '<?php return ["skip_response_codes" => \Studio\Gesso\OpenApiResponseValidator::DEFAULT_SKIP_RESPONSE_CODES];');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['5\d\d'], $result['config']['validation']['skip_response_codes'] ?? null);
    }

    #[Test]
    public function the_v2_skip_constant_at_the_nested_path_keeps_the_5xx_skip(): void
    {
        file_put_contents($this->dir . '/config/gesso.php', '<?php return ["validation" => ["skip_response_codes" => \Studio\Gesso\OpenApiResponseValidator::DEFAULT_SKIP_RESPONSE_CODES]];');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['validation' => ['skip_response_codes' => ['5\d\d']], 'laravel' => ['auto_assert' => false, 'auto_validate_request' => false, 'auto_inject_dummy_credentials' => false]], $result['config']);
        $this->assertCount(1, $result['findings']);
    }

    #[Test]
    public function the_published_skip_constant_does_not_replace_a_nested_skip_list(): void
    {
        file_put_contents($this->dir . '/config/gesso.php', '<?php return ["skip_response_codes" => \Studio\Gesso\OpenApiResponseValidator::DEFAULT_SKIP_RESPONSE_CODES, "validation" => ["skip_response_codes" => []]];');

        $this->assertSame(['validation' => ['skip_response_codes' => []], 'laravel' => ['auto_assert' => false, 'auto_validate_request' => false, 'auto_inject_dummy_credentials' => false]], ConfigMigrator::scan($this->dir)['config']);
    }

    #[Test]
    public function an_explicit_empty_v2_skip_list_stays_empty(): void
    {
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="skip_response_codes" value=""/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['spec' => ['names' => ['front']], 'validation' => ['skip_response_codes' => []]], $result['config']);
        $this->assertSame(["spec.names: Gesso 3.0 has no built-in spec name; the proposal keeps the v2 default ['front']."], $result['warnings']);
    }

    /** A v2 value equal to the v2 default still beats an existing gesso.php, as it did at runtime. */
    #[Test]
    public function an_explicit_v2_default_skip_list_overrides_gesso_php(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['validation' => ['skip_response_codes' => []]];");
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="skip_response_codes" value="5\d\d"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['spec' => ['names' => ['front']], 'validation' => ['skip_response_codes' => ['5\d\d']]], $result['config']);
    }

    /** An empty section holds no value, so it must not drop what migrates into it. */
    #[Test]
    public function an_empty_gesso_php_section_keeps_the_migrated_keys(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['validation' => []];");
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="max_errors" value="5"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['spec' => ['names' => ['front']], 'validation' => ['max_errors' => 5, 'skip_response_codes' => ['5\d\d']]], $result['config']);
    }

    /** Only a v2 project sets a removed parameter, also one that moves nowhere. */
    #[Test]
    public function a_removed_parameter_without_a_successor_keeps_the_v2_defaults(): void
    {
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="enum_spec_base_path" value="openapi"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['spec' => ['names' => ['front']], 'validation' => ['skip_response_codes' => ['5\d\d']]], $result['config']);
    }

    #[Test]
    public function a_v2_list_built_from_the_changed_constant_is_reported(): void
    {
        file_put_contents($this->dir . '/config/gesso.php', <<<'PHP'
            <?php
            use Studio\Gesso\OpenApiResponseValidator;

            return ['skip_response_codes' => [...OpenApiResponseValidator::DEFAULT_SKIP_RESPONSE_CODES, '404']];
            PHP);

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['404'], $result['config']['validation']['skip_response_codes'] ?? null);
        $this->assertStringContainsString('DEFAULT_SKIP_RESPONSE_CODES', $result['warnings'][0] ?? '');
    }

    #[Test]
    public function a_project_already_on_gesso_php_gets_no_skip_list(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['spec' => ['default' => 'front']];");
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/></extensions></phpunit>');

        $this->assertNull(ConfigMigrator::scan($this->dir)['config']);
    }

    #[Test]
    public function a_v2_threshold_without_strict_keeps_warn_only(): void
    {
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="min_response_coverage" value="60"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['response' => 60, 'strict' => false], $result['config']['coverage']['min_coverage'] ?? null);
        $this->assertStringContainsString('coverage.min_coverage.strict: Gesso 3.0 fails the run on a missed threshold by default', implode("\n", $result['warnings']));
    }

    /** v2 read `<parameter name="…"/>` and an empty value as on. */
    #[Test]
    public function a_v2_strict_flag_without_a_value_stays_on(): void
    {
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="min_response_coverage" value="60"/><parameter name="min_coverage_strict" value=""/></bootstrap></extensions></phpunit>');

        $this->assertSame(['response' => 60, 'strict' => true], ConfigMigrator::scan($this->dir)['config']['coverage']['min_coverage'] ?? null);
    }

    #[Test]
    public function an_explicit_v2_strict_true_wins_over_gesso_php_false(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['coverage' => ['min_coverage' => ['endpoint' => 80, 'strict' => false]]];");
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="min_coverage_strict" value="true"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertTrue($result['config']['coverage']['min_coverage']['strict'] ?? null);
    }

    #[Test]
    public function a_removed_threshold_flag_without_strict_says_a_miss_now_exits_one(): void
    {
        file_put_contents($this->dir . '/Makefile', "a:\n\tgesso coverage:merge --min-endpoint-coverage=80\nb:\n\tgesso coverage:merge --min-response-coverage=80 --min-coverage-strict\nc:\n\tgesso coverage:merge --min-endpoint-coverage=80 --min-coverage-strict=false\n");

        $actions = array_column(ConfigMigrator::scan($this->dir)['findings'], 'action');

        $this->assertCount(5, $actions);
        $this->assertStringContainsString('; a miss now exits 1, add strict=false to keep the warning', $actions[0]);
        $this->assertStringNotContainsString('a miss now exits 1', $actions[1] . $actions[2]);
        // An explicit false moves with its own flag, so the threshold needs no advice.
        $this->assertStringNotContainsString('a miss now exits 1', $actions[3]);
        $this->assertSame('use --min-coverage="strict=false"', $actions[4]);
    }

    #[Test]
    public function an_existing_gesso_php_alone_is_nothing_to_migrate(): void
    {
        file_put_contents($this->dir . '/gesso.php', "<?php return ['spec' => ['default' => 'front']];");

        $result = ConfigMigrator::scan($this->dir);

        $this->assertNull($result['config']);
        $this->assertSame([], $result['findings']);
    }

    #[Test]
    public function an_invalid_legacy_value_is_a_finding(): void
    {
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="strict_required" value="loud"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertContains('invalid-value', array_column($result['findings'], 'category'));
    }

    #[Test]
    public function the_test_runner_check_prefers_the_lock_file(): void
    {
        file_put_contents($this->dir . '/composer.json', '{"require-dev": {"phpunit/phpunit": "^11.5 || ^12.0", "pestphp/pest": "^3.0 || ^4.0"}}');
        file_put_contents($this->dir . '/composer.lock', '{"packages": [], "packages-dev": [{"name": "phpunit/phpunit", "version": "11.5.2"}, {"name": "pestphp/pest", "version": "v4.1.0"}]}');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['test-runner'], array_column($result['findings'], 'category'));
        $this->assertSame(ConfigMigrator::PHPUNIT_UPGRADE, $result['findings'][0]['action']);

        unlink($this->dir . '/composer.lock');
        $this->assertSame([], ConfigMigrator::scan($this->dir)['findings'], 'a constraint that allows a supported major passes');
    }

    #[Test]
    public function render_is_a_loadable_gesso_php(): void
    {
        $source = ConfigMigrator::render(['spec' => ['names' => ['a', "b'c"]], 'validation' => ['max_errors' => 0]]);

        $this->assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n", $source);
        $this->assertSame(['spec' => ['names' => ['a', "b'c"]], 'validation' => ['max_errors' => 0]], self::evaluate($source, $this->dir));
    }

    #[Test]
    public function a_v2_extension_without_specs_keeps_front(): void
    {
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="spec_base_path" value="openapi"/></bootstrap></extensions></phpunit>');

        $result = ConfigMigrator::scan($this->dir);

        $this->assertSame(['front'], $result['config']['spec']['names']);
        $this->assertStringContainsString("spec.names: Gesso 3.0 has no built-in spec name; the proposal keeps the v2 default ['front'].", implode("\n", $result['warnings']));
    }

    #[Test]
    public function declared_names_are_not_replaced_by_front(): void
    {
        file_put_contents($this->dir . '/phpunit.xml', '<phpunit><extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">'
            . '<parameter name="specs" value="api"/></bootstrap></extensions></phpunit>');

        $this->assertSame(['api'], ConfigMigrator::scan($this->dir)['config']['spec']['names']);
    }

    /** @return array<string, mixed> */
    private static function evaluate(string $source, string $dir): array
    {
        $path = $dir . '/rendered-' . uniqid() . '.php';
        file_put_contents($path, $source);

        /** @var array<string, mixed> */
        return require $path;
    }

    private static function remove(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
