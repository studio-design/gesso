<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use const PHP_BINARY;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Internal\LegacyIdentity;
use Studio\Gesso\Laravel\GessoServiceProvider;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\ValidatesOpenApiSchemaTestCase;

use function array_map;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_dir;
use function preg_replace;
use function rmdir;
use function rtrim;
use function scandir;
use function str_replace;
use function substr;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

final class OpenApiStubsCommandIntegrationTest extends TestCase
{
    private string $outputDir;

    protected function setUp(): void
    {
        $this->outputDir = sys_get_temp_dir() . '/gesso-artisan-stubs-' . uniqid('', true);
        parent::setUp();
        OpenApiSpecLoader::reset();
        LegacyIdentity::resetForTesting();
        config()->set('gesso.spec.default', 'petstore-3.0');
        config()->set('gesso.spec.base_path', dirname(__DIR__, 2) . '/fixtures/specs');
    }

    protected function tearDown(): void
    {
        foreach (is_dir($this->outputDir) ? (scandir($this->outputDir) ?: []) : [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($this->outputDir . '/' . $entry);
            }
        }
        @rmdir($this->outputDir);
        OpenApiSpecLoader::reset();
        LegacyIdentity::resetForTesting();
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function provideAn_absolute_spec_base_path_is_used_verbatimCases(): iterable
    {
        yield 'posix' => ['/abs/specs'];
        yield 'drive letter, backslash' => ['C:\\specs'];
        yield 'drive letter, slash' => ['D:/specs'];
        yield 'unc share' => ['\\\\server\\share\\specs'];
    }

    /** Issue #504: `openapi:stubs` keeps working through v3, with one extra line. */
    #[Test]
    public function the_legacy_command_name_is_an_alias_with_identical_output(): void
    {
        $currentExit = Artisan::call('gesso:stubs', ['--output-dir' => $this->outputDir, '--dry-run' => true]);
        $currentOutput = Artisan::output();
        $this->assertSame([], LegacyIdentity::warnings());

        $legacyExit = Artisan::call('openapi:stubs', ['--output-dir' => $this->outputDir, '--dry-run' => true]);

        $this->assertSame($currentExit, $legacyExit);
        $this->assertSame($currentOutput, Artisan::output());
        $this->assertSame(
            ['[Gesso] WARNING: openapi:stubs is deprecated and will be removed in Gesso '
                . LegacyIdentity::REMOVED_IN . '. Use gesso:stubs.'],
            LegacyIdentity::warnings(),
        );
    }

    #[Test]
    public function the_removed_v2_output_option_is_rejected_naming_output_dir(): void
    {
        $this->assertSame(2, Artisan::call('gesso:stubs', ['--output' => $this->outputDir]));
        $this->assertStringContainsString('--output (removed in Gesso 3.0; use --output-dir)', Artisan::output());
        $this->assertFileDoesNotExist($this->outputDir . '/GetV1PetsTest.php');
    }

    #[Test]
    public function command_is_registered_and_resolves_the_spec_from_config(): void
    {
        $exitCode = Artisan::call('gesso:stubs', ['--output-dir' => $this->outputDir]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('GetV1PetsTest.php', Artisan::output());

        // The Laravel adapter is the default, and gesso.spec.default supplies
        // the spec name the generated attribute names.
        $code = (string) file_get_contents($this->outputDir . '/GetV1PetsTest.php');
        $this->assertStringContainsString("#[OpenApiSpec('petstore-3.0')]", $code);
        $this->assertStringContainsString('use ValidatesOpenApiSchema;', $code);
        $this->assertStringContainsString('$response = $this->getJson(', $code);
        $this->assertStringContainsString("    '/v1/pets',", $code);
    }

    /**
     * Issue #1036: the documented setup has the trait on the base test case. A
     * stub that declared it again validated each response twice, the second
     * time after a one-call opt-out was spent.
     */
    #[Test]
    public function a_stub_on_a_base_class_that_owns_the_trait_validates_each_exchange_once(): void
    {
        $this->assertSame(0, Artisan::call('gesso:stubs', [
            '--output-dir' => $this->outputDir,
            '--base-class' => ValidatesOpenApiSchemaTestCase::class,
        ]));
        $file = $this->outputDir . '/GetV1PetsTest.php';
        $code = (string) file_get_contents($file);
        $this->assertStringContainsString('extends ValidatesOpenApiSchemaTestCase', $code);
        $this->assertStringNotContainsString('use ValidatesOpenApiSchema;', $code);
        $this->assertStringNotContainsString('ValidatesOpenApiSchema;', $code);

        file_put_contents($file, substr(rtrim($code), 0, -1) . <<<'PHP'

                public function test_exchange(): void
                {
                    config()->set('gesso.laravel.auto_assert', true);
                    $valid = ['data' => [['id' => 1, 'name' => 'Fido', 'tag' => null]]];
                    \Illuminate\Support\Facades\Route::get('/v1/pets', static fn() => response()->json(
                        request()->query('bad') === '1' ? ['wrong_key' => 'value'] : $valid,
                    ));

                    $this->withoutValidation()->get('/v1/pets?bad=1')->assertOk();

                    $this->get('/v1/pets')->assertOk();
                    $coverage = \Studio\Gesso\Coverage\OpenApiCoverageTracker::current()->computeCoverageOn('petstore-3.0');
                    $hits = 0;
                    foreach ($coverage['endpoints'] as $endpoint) {
                        $hits += $endpoint['endpoint'] === 'GET /v1/pets' ? array_sum(array_column($endpoint['responses'], 'hits')) : 0;
                    }
                    self::assertSame(1, $hits);

                    try {
                        $this->get('/v1/pets?bad=1');
                    } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                        self::assertStringContainsString('GET /v1/pets', $e->getMessage());

                        return;
                    }
                    self::fail('the request after the opt-out was not validated');
                }
            }

            PHP);

        $root = dirname(__DIR__, 3);
        exec(implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result',
            '--bootstrap', $root . '/vendor/autoload.php', '--filter', 'test_exchange', $file,
        ])) . ' 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));
    }

    /** Issue #696: a request built from the spec's examples passes request validation. */
    #[Test]
    public function stubs_built_from_request_examples_pass_request_validation(): void
    {
        $specs = dirname(__DIR__, 2) . '/fixtures/golden/input';
        config()->set('gesso.spec.default', 'stubs-examples');
        config()->set('gesso.spec.base_path', $specs);
        $this->assertSame(0, Artisan::call('gesso:stubs', [
            '--output-dir' => $this->outputDir,
            '--base-class' => ValidatesOpenApiSchemaTestCase::class,
        ]));

        $setUp = <<<PHP
            {
                protected function setUp(): void
                {
                    parent::setUp();
                    \\Studio\\Gesso\\Spec\\OpenApiSpecLoader::configure(
            PHP . var_export($specs, true) . <<<'PHP'
            );
                    config()->set('gesso.laravel.auto_validate_request', true);
                    \Illuminate\Support\Facades\Route::post('/pets', static fn() => response('', 201));
                    \Illuminate\Support\Facades\Route::put('/pets/{id}', static fn() => response()->noContent());
                    \Illuminate\Support\Facades\Route::patch('/pets/{id}', static fn() => response()->noContent());
                }

            PHP;
        $files = ['PostPetsTest.php', 'PutPetsIdTest.php', 'PatchPetsIdTest.php'];
        foreach ($files as $file) {
            $code = (string) file_get_contents($this->outputDir . '/' . $file);
            $code = (string) preg_replace('/^\s*\$this->markTestIncomplete\(.*\n\n/m', '', $code);
            file_put_contents($this->outputDir . '/' . $file, (string) preg_replace('/^\{\n/m', $setUp, $code, 1));
        }

        [$exit, $output] = $this->runStubs();
        $this->assertSame(0, $exit, $output);
        $this->assertMatchesRegularExpression('/^\.{3} +3 \/ 3/m', $output, 'all three stubs pass');

        // The request side really is checked: without the example's required field it fails.
        $post = $this->outputDir . '/PostPetsTest.php';
        file_put_contents($post, str_replace("'name' => 'Fido',", '', (string) file_get_contents($post)));
        [$exit, $output] = $this->runStubs();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('POST /pets', $output);
    }

    #[Test]
    public function explicit_request_prefix_is_forwarded_without_changing_the_spec_path(): void
    {
        config()->set('gesso.spec.strip_prefixes', ['/gateway', '/api']);
        $this->assertSame(0, Artisan::call('gesso:stubs', [
            '--output-dir' => $this->outputDir, '--request-prefix' => '/api/',
        ]));
        $code = (string) file_get_contents($this->outputDir . '/GetV1PetsTest.php');
        $this->assertStringContainsString("'/api/v1/pets'", $code);
        $this->assertStringContainsString('GET /v1/pets', $code);
        $this->assertStringNotContainsString('/gateway', $code);

        // Prefix changes do not overwrite the user's existing test.
        $this->assertSame(0, Artisan::call('gesso:stubs', [
            '--output-dir' => $this->outputDir, '--request-prefix' => '/other',
        ]));
        $this->assertSame($code, file_get_contents($this->outputDir . '/GetV1PetsTest.php'));
    }

    #[Test]
    public function request_prefix_is_not_inferred_from_strip_prefixes(): void
    {
        config()->set('gesso.spec.strip_prefixes', ['/api']);
        $this->assertSame(0, Artisan::call('gesso:stubs', ['--output-dir' => $this->outputDir]));
        $code = (string) file_get_contents($this->outputDir . '/GetV1PetsTest.php');
        $this->assertStringContainsString("'/v1/pets'", $code);
        $this->assertStringNotContainsString("'/api/v1/pets'", $code);
    }

    #[Test]
    public function malformed_request_prefix_is_reported_without_silent_trimming(): void
    {
        $this->assertSame(2, Artisan::call('gesso:stubs', [
            '--output-dir' => $this->outputDir, '--request-prefix' => '/api ',
        ]));
        $this->assertStringContainsString('--request-prefix', Artisan::output());
        $this->assertDirectoryDoesNotExist($this->outputDir);
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $exitCode = Artisan::call('gesso:stubs', ['--output-dir' => $this->outputDir, '--dry-run' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Would write', Artisan::output());
        $this->assertDirectoryDoesNotExist($this->outputDir);
    }

    #[Test]
    public function an_unsupported_adapter_is_a_usage_error(): void
    {
        $exitCode = Artisan::call('gesso:stubs', ['--adapter' => 'codeception']);

        $this->assertSame(2, $exitCode);
        $this->assertStringContainsString('Unsupported adapter', Artisan::output());
    }

    #[Test]
    public function a_missing_spec_is_reported_rather_than_thrown(): void
    {
        config()->set('gesso.spec.default', 'does-not-exist');

        $exitCode = Artisan::call('gesso:stubs', ['--output-dir' => $this->outputDir]);

        $this->assertSame(2, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('[GSO011] No spec found for', $output);
        $this->assertStringContainsString('does-not-exist.json', $output);
    }

    /**
     * The buggy output was `<root>/C:\\specs`, which still contains the base
     * path, so only the negative check against the root discriminates. Laravel's
     * console components strip `base_path()` from error lines while
     * `path.base` is bound, which would hide that root, so it is unbound here.
     */
    #[Test]
    #[DataProvider('provideAn_absolute_spec_base_path_is_used_verbatimCases')]
    public function an_absolute_spec_base_path_is_used_verbatim(string $basePath): void
    {
        config()->set('gesso.spec.base_path', $basePath);
        $this->app->offsetUnset('path.base');

        $this->assertSame(2, Artisan::call('gesso:stubs', ['--output-dir' => $this->outputDir]));
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());
        $this->assertStringContainsString($basePath, $output);
        $this->assertStringNotContainsString($this->app->basePath(), $output);
    }

    #[Test]
    public function a_relative_spec_base_path_is_resolved_under_the_application(): void
    {
        config()->set('gesso.spec.base_path', 'openapi');
        $this->app->offsetUnset('path.base');

        $this->assertSame(2, Artisan::call('gesso:stubs', ['--output-dir' => $this->outputDir]));
        $this->assertStringContainsString(
            $this->app->basePath('openapi'),
            (string) preg_replace('/\s+/', ' ', Artisan::output()),
        );
    }

    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [GessoServiceProvider::class];
    }

    /** @return array{int, string} exit code and output */
    private function runStubs(): array
    {
        $root = dirname(__DIR__, 3);
        exec(implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result',
            '--bootstrap', $root . '/vendor/autoload.php', $this->outputDir,
        ])) . ' 2>&1', $lines, $exit);

        return [$exit, implode("\n", $lines)];
    }
}
