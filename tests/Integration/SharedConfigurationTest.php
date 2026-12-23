<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const PHP_BINARY;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Version;
use Symfony\Component\Process\Process;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function str_replace;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;
use function var_export;
use function version_compare;

final class SharedConfigurationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/gesso-shared-' . uniqid();
        mkdir($this->directory . '/subdir', 0o755, true);
        mkdir($this->directory . '/specs');
        file_put_contents($this->directory . '/specs/api.json', '{"openapi":"3.1.0","info":{"title":"test","version":"1"},"paths":{}}');
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        file_put_contents($this->directory . '/phpunit.xml', <<<XML
            <phpunit bootstrap="{$autoload}" defaultTestSuite="Contract">
                <testsuites><testsuite name="Contract"><file>ContractTest.php</file></testsuite></testsuites>
                <extensions><bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension">
                    <parameter name="config" value="gesso.php"/>
                </bootstrap></extensions>
            </phpunit>
            XML);
        file_put_contents($this->directory . '/ContractTest.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Studio\Gesso\Tests\SharedFixture;
            use Illuminate\Config\Repository;
            use Illuminate\Foundation\Application;
            use PHPUnit\Framework\TestCase;
            use Studio\Gesso\Laravel\GessoServiceProvider;
            use Studio\Gesso\Spec\OpenApiSpecLoader;
            use Studio\Gesso\Validation\Support\DiscriminatorEnforcement;
            use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;
            use Studio\Gesso\ValidationOutput;
            use Studio\Gesso\ValidationOutputFormat;
            final class ContractTest extends TestCase {
                public function test_shared_settings(): void {
                    $app = new Application(__DIR__);
                    $config = new Repository();
                    $app->instance('config', $config);
                    (new GessoServiceProvider($app))->register();
                    self::assertSame(__DIR__ . '/specs', OpenApiSpecLoader::getBasePath());
                    self::assertSame(['/api,v2'], OpenApiSpecLoader::getStripPrefixes());
                    self::assertSame('/api,v2', $config->get('gesso.spec.strip_prefixes')[0]);
                    self::assertSame(__DIR__ . '/specs', $config->get('gesso.spec.base_path'));
                    self::assertSame('api', $config->get('gesso.spec.default'));
                    self::assertSame(['api'], $config->get('gesso.spec.names'));
                    self::assertSame('api', ValidationPolicyDefaults::defaultSpec());
                    self::assertSame(7, ValidationPolicyDefaults::maxErrors());
                    self::assertSame(7, $config->get('gesso.validation.max_errors'));
                    self::assertSame(['5[0-9]{2,2}'], ValidationPolicyDefaults::skipResponseCodes());
                    self::assertSame(['5[0-9]{2,2}'], $config->get('gesso.validation.skip_response_codes'));
                    self::assertSame([], ValidationPolicyDefaults::skipRequestValidationResponseCodes());
                    self::assertSame([], $config->get('gesso.validation.skip_request_validation_response_codes'));
                    self::assertFalse(DiscriminatorEnforcement::isEnabled());
                    self::assertFalse($config->get('gesso.validation.enforce_discriminator'));
                    self::assertSame(ValidationOutputFormat::Json, ValidationOutput::format());
                }
            }
            PHP);
        $this->writeConfig();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->directory);
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: string}> */
    public static function provideMalformed_configuration_is_fatal_even_without_fail_on_warningCases(): iterable
    {
        yield 'unknown key' => ["<?php return ['validation' => ['max_error' => 2]];", 'validation.max_error'];
        yield 'invalid boolean' => ["<?php return ['validation' => ['enforce_discriminator' => 'nope']];", 'validation.enforce_discriminator'];
        yield 'wrong return' => ['<?php return false;', 'array'];
        yield 'syntax error' => ['<?php return [;', 'could not be evaluated', 'GSO010'];
        yield 'exception' => ["<?php throw new RuntimeException('config failed');", 'config failed', 'GSO010'];
    }

    /** @return iterable<string, array{array<string, mixed>, null, list<string>, int}> */
    public static function provideShared_spec_settings_preserve_bootstrap_loader_settingsCases(): iterable
    {
        // Without a shared base path the loader and its cached spec are kept: one fetch.
        yield 'shared prefixes' => [['strip_prefixes' => ['/api']], null, ['/api'], 1];
        yield 'null base path' => [['base_path' => null, 'strip_prefixes' => ['/api']], null, ['/api'], 1];
        yield 'comma stays in prefix' => [['strip_prefixes' => ['/api,v2']], null, ['/api,v2'], 1];
        yield 'explicit empty list clears bootstrap prefixes' => [['strip_prefixes' => []], null, [], 1];
        yield 'omitted prefixes preserve bootstrap prefixes' => [[], null, ['/bootstrap'], 1];
        // A shared base path re-configures the loader, which evicts the cache: the eager load fetches again.
        yield 'shared base path keeps remote settings and bootstrap prefixes' => [['base_path' => 'shared-specs'], null, ['/bootstrap'], 2];
        yield 'shared base path with prefixes' => [['base_path' => 'specs', 'strip_prefixes' => ['/api']], null, ['/api'], 2];
        yield 'shared base path with empty list clears bootstrap prefixes' => [['base_path' => 'specs', 'strip_prefixes' => []], null, [], 2];
    }

    /**
     * @param array<string, mixed> $specSettings
     * @param list<string> $expectedPrefixes
     */
    #[Test]
    #[DataProvider('provideShared_spec_settings_preserve_bootstrap_loader_settingsCases')]
    public function shared_spec_settings_preserve_bootstrap_loader_settings(
        array $specSettings,
        ?string $xmlPrefixes,
        array $expectedPrefixes,
        int $bootFetches,
    ): void {
        mkdir($this->directory . '/shared-specs');
        file_put_contents($this->directory . '/gesso.php', '<?php return ' . var_export([
            'spec' => $specSettings + ['names' => ['api']],
        ], true) . ';');
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        file_put_contents($this->directory . '/bootstrap.php', '<?php require ' . var_export($autoload, true) . ';' . <<<'PHP'
            $client = new \Studio\Gesso\Tests\Helpers\FakeHttpClient([
                'https://specs.example.com/api.json' => static fn () =>
                    \Studio\Gesso\Tests\Helpers\FakeHttpClient::jsonResponse(
                        '{"openapi":"3.1.0","info":{"title":"remote","version":"1"},"paths":{"/v1/pets":{"get":{"responses":{"200":{"description":"OK"}}}}}}',
                    ),
            ]);
            \Studio\Gesso\Spec\OpenApiSpecLoader::configure(
                __DIR__ . '/specs',
                ['/bootstrap'],
                httpClient: $client,
                requestFactory: new \GuzzleHttp\Psr7\HttpFactory(),
                allowRemoteRefs: true,
                allowedRemoteRefHosts: ['specs.example.com'],
                maxRemoteRefBytes: 2048,
                remoteSpecs: ['api' => 'https://specs.example.com/api.json'],
            );
            \Studio\Gesso\Spec\OpenApiSpecLoader::load('api');
            $GLOBALS['sharedConfigHttpClient'] = $client;
            PHP);
        $this->replace('phpunit.xml', $autoload, $this->directory . '/bootstrap.php');
        if ($xmlPrefixes !== null) {
            $this->replace('phpunit.xml', '</bootstrap>', '<parameter name="strip_prefixes" value="' . $xmlPrefixes . '"/></bootstrap>');
        }
        file_put_contents($this->directory . '/ContractTest.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Studio\Gesso\Tests\SharedFixture;
            use Illuminate\Config\Repository;
            use Illuminate\Foundation\Application;
            use PHPUnit\Framework\TestCase;
            use Studio\Gesso\Laravel\GessoServiceProvider;
            use Studio\Gesso\OpenApiRequestValidator;
            use Studio\Gesso\Spec\OpenApiSpecLoader;
            final class ContractTest extends TestCase {
                public function test_bootstrap_settings(): void {
                    $expected = EXPECTED_PREFIXES;
                    self::assertSame($expected, OpenApiSpecLoader::getStripPrefixes());
                    self::assertSame(__DIR__ . '/' . EXPECTED_BASE, OpenApiSpecLoader::getBasePath());
                    self::assertCount(BOOT_FETCHES, $GLOBALS['sharedConfigHttpClient']->sentUrls());
                    OpenApiSpecLoader::clearCache();
                    self::assertSame('remote', OpenApiSpecLoader::load('api')['info']['title']);
                    self::assertCount(BOOT_FETCHES + 1, $GLOBALS['sharedConfigHttpClient']->sentUrls());
                    $result = (new OpenApiRequestValidator())->validate(
                        'api', 'GET', ($expected[0] ?? '') . '/v1/pets', [], [], \Studio\Gesso\DecodedBody::absent(),
                    );
                    self::assertTrue($result->isValid());
                    self::assertSame('/v1/pets', $result->matchedPath());
                    $app = new Application(__DIR__);
                    $config = new Repository();
                    $app->instance('config', $config);
                    (new GessoServiceProvider($app))->register();
                    self::assertSame(SHARED_PREFIXES, $config->get('gesso.spec.strip_prefixes'));
                }
            }
            PHP);
        $this->replace('ContractTest.php', 'EXPECTED_PREFIXES', var_export($expectedPrefixes, true));
        $this->replace('ContractTest.php', 'BOOT_FETCHES', (string) $bootFetches);
        $this->replace('ContractTest.php', 'EXPECTED_BASE', var_export($specSettings['base_path'] ?? 'specs', true));
        $this->replace('ContractTest.php', 'SHARED_PREFIXES', var_export($specSettings['strip_prefixes'] ?? [], true));

        $process = $this->runPhpunit($this->directory);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    #[Test]
    public function both_adapters_share_typed_settings_and_paths_from_another_working_directory(): void
    {
        foreach ([$this->directory, $this->directory . '/subdir'] as $cwd) {
            $process = $this->runPhpunit($cwd);
            $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            $this->assertFileExists($this->directory . '/build/coverage.json');
        }
    }

    #[Test]
    public function symfony_hooks_default_from_the_shared_file_without_overrides(): void
    {
        file_put_contents($this->directory . '/specs/api.json', '{"openapi":"3.1.0","info":{"title":"test","version":"1"},"paths":{"/pets":{"get":{"responses":{"200":{"description":"OK","content":{"application/json":{"schema":{"type":"array","items":{"type":"object","properties":{"id":{"type":"integer"}}}}}}}}}}}}');
        file_put_contents($this->directory . '/ContractTest.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace Studio\Gesso\Tests\SharedFixture;
            use PHPUnit\Framework\TestCase;
            use Studio\Gesso\Symfony\OpenApiAssertions;
            use Symfony\Component\HttpFoundation\JsonResponse;
            use Symfony\Component\HttpFoundation\Request;
            final class ContractTest extends TestCase {
                use OpenApiAssertions;
                public function test_symfony_defaults(): void {
                    $body = [];
                    for ($i = 0; $i < 30; $i++) {
                        $body[] = ['id' => 'not-an-int'];
                    }
                    $this->assertOpenApiResponse(new JsonResponse($body), Request::create('/api,v2/pets', 'GET'));
                }
            }
            PHP);
        $this->replace('gesso.php', "'format' => 'json'", "'format' => 'text'");

        $process = $this->runPhpunit($this->directory);

        $output = $process->getOutput();
        $this->assertSame(1, $process->getExitCode(), $output . $process->getErrorOutput());
        $this->assertStringContainsString('(spec: api)', $output);
        $this->assertSame(7, substr_count($output, 'must match the type: integer'), $output);
    }

    #[Test]
    public function empty_string_boolean_is_false_in_both_adapters(): void
    {
        $this->replace('gesso.php', "'off'", "''");
        $process = $this->runPhpunit($this->directory);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    #[Test]
    public function application_values_win_and_arrays_are_replaced_whole(): void
    {
        $this->replace('ContractTest.php', '$config = new Repository();', <<<'PHP'
            $config = new Repository(['gesso' => [
                'validation' => ['max_errors' => 3, 'skip_response_codes' => []],
                'laravel' => ['route_parity' => ['external_operation_ids' => ['local']]],
            ]]);
            PHP);
        $this->replace('ContractTest.php', "assertSame(7, \$config->get('gesso.validation.max_errors'))", "assertSame(3, \$config->get('gesso.validation.max_errors'))");
        $this->replace('ContractTest.php', "assertSame(['5[0-9]{2,2}'], \$config->get('gesso.validation.skip_response_codes'))", "assertSame([], \$config->get('gesso.validation.skip_response_codes'))");
        $this->replace('gesso.php', "'spec' =>", "'laravel' => ['auto_inject_dummy_credentials' => 'bearer', 'route_parity' => ['external_operation_ids' => ['root1', 'root2'], 'external_openapi_paths' => ['/external'], 'excluded_route_names' => ['root.*']]], 'spec' =>");
        $this->replace('ContractTest.php', '(new GessoServiceProvider($app))->register();', <<<'PHP'
            (new GessoServiceProvider($app))->register();
            self::assertSame('bearer', $config->get('gesso.laravel.auto_inject_dummy_credentials'));
            self::assertSame(['local'], $config->get('gesso.laravel.route_parity.external_operation_ids'));
            self::assertSame(['/external'], $config->get('gesso.laravel.route_parity.external_openapi_paths'));
            self::assertSame(['root.*'], $config->get('gesso.laravel.route_parity.excluded_route_names'));
            PHP);
        $process = $this->runPhpunit($this->directory);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    #[Test]
    public function shared_coverage_threshold_fails_a_run_with_an_uncovered_response(): void
    {
        file_put_contents($this->directory . '/specs/api.json', '{"openapi":"3.1.0","info":{"title":"test","version":"1"},"paths":{"/pets":{"get":{"responses":{"200":{"description":"OK"}}}}}}');
        $this->replace('gesso.php', "'report_output' =>", "'min_coverage' => ['response' => 100, 'strict' => true], 'report_output' =>");
        $process = $this->runPhpunit($this->directory);
        $this->assertNotSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('100', $process->getOutput() . $process->getErrorOutput());
        $this->assertFileExists($this->directory . '/build/coverage.json');
    }

    #[Test]
    public function shared_constrained_response_threshold_reaches_the_extension(): void
    {
        // The run validates nothing, so the strict gate fails as GSO406
        // only if the extension received the member.
        $this->replace('gesso.php', "'report_output' =>", "'min_coverage' => ['constrained_response' => 100, 'strict' => true], 'report_output' =>");
        $process = $this->runPhpunit($this->directory);
        $this->assertNotSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('[GSO406]', $process->getOutput() . $process->getErrorOutput());
    }

    #[Test]
    public function conventional_file_is_discovered_beside_phpunit_xml(): void
    {
        $this->replace('phpunit.xml', '<parameter name="config" value="gesso.php"/>', '');
        $process = $this->runPhpunit($this->directory . '/subdir');
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    #[Test]
    public function environment_keeps_priority_over_the_file(): void
    {
        $this->replace('ContractTest.php', 'ValidationOutputFormat::Json, ValidationOutput::format()', 'ValidationOutputFormat::Text, ValidationOutput::format()');
        $process = $this->runPhpunit($this->directory, ['GESSO_VALIDATION_FORMAT' => 'text']);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    #[Test]
    public function removed_v2_parameters_are_fatal_and_name_their_replacement(): void
    {
        $this->replace('phpunit.xml', '</bootstrap>', '<parameter name="max_errors" value="3"/><parameter name="validation_output" value="text"/></bootstrap>');
        $process = $this->runPhpunit($this->directory);
        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertSame(self::configurationErrorExit(), $process->getExitCode(), $output);
        $this->assertStringContainsString("'max_errors' -> validation.max_errors", $output);
        $this->assertStringContainsString("'validation_output' -> validation.format", $output);
    }

    #[Test]
    #[DataProvider('provideMalformed_configuration_is_fatal_even_without_fail_on_warningCases')]
    public function malformed_configuration_is_fatal_even_without_fail_on_warning(string $source, string $diagnostic, string $code = 'GSO901'): void
    {
        file_put_contents($this->directory . '/gesso.php', $source);
        $process = $this->runPhpunit($this->directory);
        $this->assertSame(self::configurationErrorExit(), $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString("FATAL: [{$code}]", $process->getErrorOutput());
        $this->assertStringContainsString($diagnostic, $process->getErrorOutput());
    }

    #[Test]
    public function missing_explicit_file_is_fatal(): void
    {
        $this->replace('phpunit.xml', 'value="gesso.php"', 'value="missing.php"');
        $process = $this->runPhpunit($this->directory);
        $this->assertSame(self::configurationErrorExit(), $process->getExitCode());
        $this->assertStringContainsString('missing.php', $process->getErrorOutput());
    }

    /**
     * A configuration error ends the run while extensions load. PHPUnit 13.5+
     * reports that exit as a premature end with status 2, and no extension
     * API lets the run end there with another status (issue #954).
     */
    private static function configurationErrorExit(): int
    {
        return version_compare(Version::id(), '13.5.0', '<') ? 1 : 2;
    }

    private function writeConfig(): void
    {
        file_put_contents($this->directory . '/gesso.php', '<?php return ' . var_export([
            'spec' => ['base_path' => 'specs', 'names' => ['api'], 'default' => 'api', 'strip_prefixes' => ['/api,v2']],
            'validation' => [
                'max_errors' => 7,
                'enforce_discriminator' => 'off',
                'skip_response_codes' => ['5[0-9]{2,2}'],
                'skip_request_validation_response_codes' => [],
                'format' => 'json',
            ],
            'coverage' => ['report_output' => ['json' => 'build/coverage.json']],
            'phpunit' => ['default_testsuite_as_full' => true],
        ], true) . ';');
    }

    /** @param array<string, string> $environment */
    private function runPhpunit(string $cwd, array $environment = []): Process
    {
        $process = new Process([
            PHP_BINARY, dirname(__DIR__, 2) . '/vendor/bin/phpunit',
            '--configuration=' . $this->directory . '/phpunit.xml', '--colors=never',
        ], $cwd, $environment + ['GESSO_VALIDATION_FORMAT' => false, 'GESSO_BASELINE_GENERATE' => false]);
        $process->run();

        return $process;
    }

    private function replace(string $file, string $from, string $to): void
    {
        $path = $this->directory . '/' . $file;
        file_put_contents($path, str_replace($from, $to, file_get_contents($path)));
    }
}
