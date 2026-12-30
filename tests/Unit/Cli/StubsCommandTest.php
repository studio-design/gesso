<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const FILE_APPEND;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\Cli\StubsCommand;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Stubs\StubGenerator;
use Studio\Gesso\Stubs\StubRenderer;
use Studio\Gesso\Symfony\HttpFoundationBody;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;
use Studio\Gesso\Tests\Helpers\ValidatesOpenApiSchemaTestCase;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;
use function preg_match;
use function preg_replace;
use function scandir;
use function sort;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_contains;
use function str_replace;
use function strtolower;
use function substr;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;
use function var_export;

class StubsCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    use RemovesDirectories;
    private string $workDir;
    private string $stdout = '';
    private string $stderr = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/gesso-stubs-' . uniqid('', true);
        mkdir($this->workDir);
        OpenApiSpecLoader::reset();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->workDir);
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function provideEvery_adapter_generates_syntactically_valid_phpCases(): iterable
    {
        foreach (StubRenderer::ADAPTERS as $adapter) {
            yield $adapter => [$adapter];
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideRequest_prefix_changes_only_the_generated_request_targetCases(): iterable
    {
        foreach (['laravel', 'symfony', 'pest'] as $adapter) {
            yield $adapter . ' nested prefix' => [$adapter, '/api/v1/', '/api/v1'];
            yield $adapter . ' encoded and quoted prefix' => [$adapter, "/team's%20api", "/team's%20api"];
            yield $adapter . ' root prefix' => [$adapter, '/', ''];
            yield $adapter . ' empty prefix' => [$adapter, '', ''];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function provideRejects_invalid_request_prefix_before_writing_filesCases(): iterable
    {
        foreach (['api', 'https://example.test/api', '//example.test/api', '/api?q=1', '/api#fragment', '/api path', "/api\n", '/api\\path', '/api%ZZ'] as $prefix) {
            yield $prefix => [$prefix];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function provideA_method_key_that_would_leave_the_output_directory_is_refusedCases(): iterable
    {
        yield 'slash' => ['X/../../escaped/Evil'];
        yield 'backslash' => ['X\\..\\..\\escaped\\Evil'];
        yield 'nul' => ["X\0Evil"];
    }

    /** @return iterable<string, array{string}> */
    public static function provideA_custom_method_key_cannot_inject_code_into_the_class_declarationCases(): iterable
    {
        yield 'phpunit' => ['phpunit'];
        yield 'laravel' => ['laravel'];
        yield 'symfony' => ['symfony'];
    }

    /** @return iterable<string, array{string, bool}> */
    public static function provideThe_laravel_trait_is_declared_only_when_the_base_class_lacks_itCases(): iterable
    {
        yield 'base owns it' => [ValidatesOpenApiSchemaTestCase::class, false];
        yield 'leading backslash' => ['\\' . ValidatesOpenApiSchemaTestCase::class, false];
        yield 'base without it' => [\Orchestra\Testbench\TestCase::class, true];
        yield 'base that cannot be autoloaded' => ['Acme\Missing\TestCase', true];
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<string, mixed>, null|string, string}> */
    public static function provideA_schema_level_example_fills_the_request_when_the_media_type_has_noneCases(): iterable
    {
        yield '3.0 schema example' => ['3.0.3', ['example' => ['name' => 'Rex']], ['example' => 25], 'Rex', '25'];
        yield '3.1 schema examples' => ['3.1.0', ['examples' => [['name' => 'Rex']]], ['examples' => [25]], 'Rex', '25'];
        yield '3.2 schema examples' => ['3.2.0', ['examples' => [['name' => 'Rex']]], ['examples' => [25]], 'Rex', '25'];
        // `examples` is not a Schema keyword before 3.1.
        yield '3.0 schema examples are not examples' => ['3.0.3', ['examples' => [['name' => 'Rex']]], ['examples' => [25]], null, '1'];
    }

    #[Test]
    public function parses_every_supported_flag(): void
    {
        $this->assertSame(
            [
                'invalid_options' => [],
                'spec' => 'openapi.json',
                'coverage' => 'build/coverage.json',
                'spec_name' => 'front',
                'adapter' => 'laravel',
                'output_dir' => 'tests/Contract',
                'namespace' => 'Tests\Contract',
                'base_class' => 'Tests\TestCase',
                'request_prefix' => '/api',
                'format' => 'json',
                'output_file' => 'build/stubs.json',
                'dry_run' => true,
            ],
            StubsCommand::parseArgv([
                '--spec=openapi.json',
                '--coverage=build/coverage.json',
                '--spec-name=front',
                '--adapter=laravel',
                '--output-dir=tests/Contract',
                '--namespace=Tests\Contract',
                '--base-class=Tests\TestCase',
                '--request-prefix=/api',
                '--format=json',
                '--output-file=build/stubs.json',
                '--dry-run',
            ]),
        );
    }

    #[Test]
    public function dry_run_reads_the_same_false_spellings_as_every_other_gesso_flag(): void
    {
        foreach (['0', 'false', 'no'] as $spelling) {
            $this->assertFalse(StubsCommand::parseArgv(['--dry-run=' . $spelling])['dry_run'] ?? null, $spelling);
        }
        $this->assertTrue(StubsCommand::parseArgv(['--dry-run=1'])['dry_run'] ?? null);
    }

    #[Test]
    public function rejects_unknown_arguments_and_adapters(): void
    {
        $this->assertSame(
            StubsCommand::EXIT_USAGE,
            $this->command()->run(StubsCommand::parseArgv(['--spec=x.json', '--nope'])),
        );
        $this->assertStringContainsString('--nope', $this->stderr);

        $this->stderr = '';
        $this->assertSame(
            StubsCommand::EXIT_USAGE,
            $this->command()->run(StubsCommand::parseArgv(['--spec=x.json', '--adapter=codeception'])),
        );
        $this->assertStringContainsString('Unsupported --adapter=codeception', $this->stderr);
    }

    #[Test]
    public function a_stray_positional_token_is_a_usage_error(): void
    {
        $options = StubsCommand::parseArgv(['stubs', '--spec=x.json']);
        $this->assertSame(['stubs'], $options['invalid_options']);

        $this->assertSame(StubsCommand::EXIT_USAGE, $this->command()->run($options));
        $this->assertStringStartsWith('[Gesso] Unknown argument(s): stubs', $this->stderr);
    }

    #[Test]
    public function requires_a_spec(): void
    {
        $this->assertSame(StubsCommand::EXIT_USAGE, $this->command()->run(StubsCommand::parseArgv([])));
        $this->assertStringContainsString('--spec is required', $this->stderr);
    }

    #[Test]
    public function reports_an_unreadable_spec(): void
    {
        $this->assertSame(
            StubsCommand::EXIT_USAGE,
            $this->command()->run(StubsCommand::parseArgv(['--spec=' . $this->workDir . '/missing.json'])),
        );
        $this->assertStringContainsString('Spec is not a readable file', $this->stderr);
    }

    #[Test]
    public function the_removed_v2_output_spelling_is_a_usage_error_naming_output_dir(): void
    {
        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(),
            '--output=' . $this->workDir . '/a',
        ]));

        $this->assertSame(StubsCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('Unknown argument(s): --output (removed in Gesso 3.0; use --output-dir)', $this->stderr);
        $this->assertDirectoryDoesNotExist($this->workDir . '/a');
    }

    #[Test]
    public function stubs_only_the_responses_the_coverage_document_does_not_report_as_validated(): void
    {
        $spec = $this->writeSpec();
        $coverage = $this->writeCoverage([
            'GET /pets' => [['200', 'application/json', 'validated']],
            'POST /pets' => [['201', 'application/json', 'uncovered']],
        ]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--coverage=' . $coverage,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        // GET /pets is fully validated, so only POST /pets is left to write.
        $this->assertSame(['PostPetsTest.php'], $this->generatedFiles());
        $this->assertStringContainsString('1 file covering 1 uncovered response', $this->stdout);
    }

    #[Test]
    public function a_skipped_response_still_gets_a_stub(): void
    {
        $spec = $this->writeSpec();
        $coverage = $this->writeCoverage([
            'GET /pets' => [['200', 'application/json', 'skipped']],
            'POST /pets' => [['201', 'application/json', 'validated']],
        ]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--coverage=' . $coverage,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(['GetPetsTest.php'], $this->generatedFiles());
    }

    #[Test]
    public function without_a_coverage_document_the_whole_spec_is_stubbed(): void
    {
        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(),
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(['GetPetsTest.php', 'PostPetsTest.php'], $this->generatedFiles());
    }

    #[Test]
    public function reports_nothing_to_stub_when_every_response_is_validated(): void
    {
        $spec = $this->writeSpec();
        $coverage = $this->writeCoverage([
            'GET /pets' => [['200', 'application/json', 'validated']],
            'POST /pets' => [['201', 'application/json', 'validated']],
        ]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--coverage=' . $coverage,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $this->assertStringContainsString('nothing to stub', $this->stdout);
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    #[Test]
    public function a_violated_row_gets_no_stub(): void
    {
        $spec = $this->writeSpec();
        $coverage = $this->writeCoverage([
            'GET /pets' => [['200', 'application/json', 'validated']],
            'POST /pets' => [['201', 'application/json', 'violated']],
        ]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--coverage=' . $coverage,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $this->assertStringContainsString('nothing to stub', $this->stdout);
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    #[Test]
    public function never_overwrites_an_existing_file(): void
    {
        $spec = $this->writeSpec();
        mkdir($this->workDir . '/out');
        file_put_contents($this->workDir . '/out/GetPetsTest.php', '<?php // hand-written');

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(
            '<?php // hand-written',
            file_get_contents($this->workDir . '/out/GetPetsTest.php'),
        );
        $this->assertStringContainsString('already exists and was left untouched', $this->stdout);
        $this->assertStringContainsString('PostPetsTest.php', $this->stdout);
    }

    /** Issue #1038: runs the first code block of that section in docs/stubs.md as it is written. */
    #[Test]
    public function the_documented_commands_keep_two_specs_with_the_same_path_apart(): void
    {
        $root = dirname(__DIR__, 3);
        $found = preg_match(
            '/^## Two specs with the same path$.*?^```bash\n(.*?)^```$/ms',
            (string) file_get_contents($root . '/docs/stubs.md'),
            $documented,
        );
        $this->assertSame(1, $found);
        mkdir($this->workDir . '/openapi');
        foreach (['front' => 'string', 'admin' => 'integer'] as $name => $type) {
            $this->writeInlineSpec('openapi/' . $name, ['/pets' => ['get' => ['responses' => [
                '200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['type' => $type]]]],
            ]]]]);
        }
        $php = escapeshellarg(PHP_BINARY) . ' ';
        $commands = 'cd ' . escapeshellarg($this->workDir) . "\n"
            . str_replace('vendor/bin/gesso', $php . escapeshellarg($root . '/bin/gesso'), $documented[1]);

        exec('sh -ec ' . escapeshellarg($commands) . ' 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));

        $edited = $this->workDir . '/tests/Contract/Admin/GetPetsTest.php';
        file_put_contents($edited, "\n// edited\n", FILE_APPEND);
        $before = file_get_contents($edited);
        exec('sh -ec ' . escapeshellarg($commands) . ' 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));
        $this->assertSame($before, file_get_contents($edited));

        exec($php . escapeshellarg($root . '/vendor/bin/phpunit') . ' --no-configuration --do-not-cache-result --bootstrap '
            . escapeshellarg($root . '/vendor/autoload.php') . ' --list-tests ' . escapeshellarg($this->workDir . '/tests') . ' 2>&1', $listed, $exit);
        $this->assertSame(0, $exit, implode("\n", $listed));
        $this->assertStringContainsString('Tests\Contract\Front\GetPetsTest::', implode("\n", $listed));
        $this->assertStringContainsString('Tests\Contract\Admin\GetPetsTest::', implode("\n", $listed));
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(),
            '--output-dir=' . $this->workDir . '/out',
            '--dry-run',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $this->assertStringContainsString('Would write 2 files', $this->stdout);
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    #[Test]
    public function output_is_byte_identical_across_runs(): void
    {
        $spec = $this->writeSpec();

        $this->command()->run(StubsCommand::parseArgv(['--spec=' . $spec, '--output-dir=' . $this->workDir . '/a']));
        $this->command()->run(StubsCommand::parseArgv(['--spec=' . $spec, '--output-dir=' . $this->workDir . '/b']));

        foreach (['GetPetsTest.php', 'PostPetsTest.php'] as $file) {
            $this->assertSame(
                file_get_contents($this->workDir . '/a/' . $file),
                file_get_contents($this->workDir . '/b/' . $file),
            );
        }
    }

    #[Test]
    #[DataProvider('provideEvery_adapter_generates_syntactically_valid_phpCases')]
    public function every_adapter_generates_syntactically_valid_php(string $adapter): void
    {
        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(),
            '--adapter=' . $adapter,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $files = $this->generatedFiles();
        $this->assertNotSame([], $files);

        foreach ($files as $file) {
            $output = [];
            $status = 0;
            exec(
                escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($this->workDir . '/out/' . $file) . ' 2>&1',
                $output,
                $status,
            );
            $this->assertSame(0, $status, implode("\n", $output));
        }
    }

    #[Test]
    #[DataProvider('provideThe_laravel_trait_is_declared_only_when_the_base_class_lacks_itCases')]
    public function the_laravel_trait_is_declared_only_when_the_base_class_lacks_it(string $baseClass, bool $declared): void
    {
        $spec = $this->writeInlineSpec('traitowner', ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--base-class=' . $baseClass,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $file = $this->workDir . '/out/GetPetsTest.php';
        $code = (string) file_get_contents($file);
        $this->assertSame($declared, str_contains($code, 'use Studio\Gesso\Laravel\ValidatesOpenApiSchema;'));
        $this->assertSame($declared, str_contains($code, '    use ValidatesOpenApiSchema;'));
        $this->assertSame(0, $this->lint($file));
    }

    #[Test]
    public function a_base_class_whose_parent_is_not_installed_still_gets_a_stub(): void
    {
        $spec = $this->writeInlineSpec('brokenbase', ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]]);
        $autoload = static function (string $class): void {
            if ($class === 'Acme\BrokenBase\TestCase') {
                eval('namespace Acme\BrokenBase; abstract class TestCase extends NotInstalled {}');
            }
        };
        spl_autoload_register($autoload);

        try {
            $exit = $this->command()->run(StubsCommand::parseArgv([
                '--spec=' . $spec,
                '--adapter=laravel',
                '--base-class=Acme\BrokenBase\TestCase',
                '--output-dir=' . $this->workDir . '/out',
            ]));
        } finally {
            spl_autoload_unregister($autoload);
        }

        $this->assertSame(StubsCommand::EXIT_OK, $exit, $this->stderr);
        $this->assertStringContainsString(
            '    use ValidatesOpenApiSchema;',
            (string) file_get_contents($this->workDir . '/out/GetPetsTest.php'),
        );
    }

    #[Test]
    public function paths_that_normalize_to_the_same_class_name_both_get_a_file(): void
    {
        // `/foo-bar` and `/foo/bar` both studly-case to GetFooBarTest; without
        // disambiguation the second would be reported as an existing file and
        // its uncovered responses would be lost.
        $spec = $this->writeInlineSpec('collide', [
            '/foo-bar' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]]]],
            '/foo/bar' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]]]],
        ]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $files = $this->generatedFiles();
        $this->assertCount(2, $files);
        $this->assertStringNotContainsString('already exists', $this->stdout);

        // Each colliding name carries a digest of its own endpoint, so it does
        // not shift when an unrelated operation joins or leaves the spec.
        $this->assertSame($files, $this->rerunClassNamesFor($spec));
    }

    #[Test]
    public function a_colliding_name_stays_suffixed_when_coverage_hides_the_other_side(): void
    {
        $spec = $this->writeInlineSpec('collide', [
            '/foo-bar' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]]]],
            '/foo/bar' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]]]],
        ]);

        // First run: neither is covered, so both are written.
        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));
        $both = $this->generatedFiles();
        $this->assertCount(2, $both);

        // Second run: /foo-bar has since been covered, so only /foo/bar is
        // left to stub. Its name must still be the suffixed one. Resolving
        // names against the uncovered subset would drop the suffix, landing on
        // the file /foo-bar already owns — where never-overwrite would report
        // it as existing and the uncovered operation would be lost.
        $coverage = $this->writeCoverage(['GET /foo-bar' => [['200', 'application/json', 'validated']]], 'collide');
        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--coverage=' . $coverage,
            '--output-dir=' . $this->workDir . '/second',
        ]));

        $second = $this->generatedFiles('second');
        $this->assertCount(1, $second);
        $this->assertContains($second[0], $both);
        $this->assertNotSame('GetFooBarTest.php', $second[0]);
    }

    #[Test]
    public function a_form_request_body_is_sent_as_fields_rather_than_json(): void
    {
        $spec = $this->writeInlineSpec('form', ['/login' => ['post' => [
            'requestBody' => ['content' => ['application/x-www-form-urlencoded' => [
                'schema' => ['type' => 'object'],
                'example' => ['username' => 'alice'],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // FormBodyDecoder::toFieldMap() reads a decoded field map, so the
        // fields have to reach Symfony as request parameters — postJson()
        // would send {"username":"alice"} under a form Content-Type.
        $code = (string) file_get_contents($this->workDir . '/out/PostLoginTest.php');
        $this->assertStringNotContainsString('postJson', $code);
        $this->assertStringNotContainsString('{"username"', $code);
        $this->assertStringContainsString('$response = $this->post(', $code);
        $this->assertStringContainsString('$fields = [', $code);
        $this->assertStringContainsString("'username' => 'alice',", $code);
    }

    #[Test]
    public function a_multipart_request_body_declares_its_content_type(): void
    {
        // Request::create() defaults the write methods to urlencoded and
        // leaves PATCH without a Content-Type, and an UploadedFile in the
        // array does not change the header — so the media type has to be
        // declared or the request never matches its own requestBody.
        $spec = $this->writeInlineSpec('multipart', ['/avatars' => ['patch' => [
            'requestBody' => ['content' => ['multipart/form-data' => [
                'schema' => ['type' => 'object'],
                'example' => ['avatar' => 'binary'],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        foreach (['laravel' => 'out', 'symfony' => 'sym'] as $adapter => $directory) {
            $this->command()->run(StubsCommand::parseArgv([
                '--spec=' . $spec,
                '--adapter=' . $adapter,
                '--output-dir=' . $this->workDir . '/' . $directory,
            ]));
            $code = (string) file_get_contents($this->workDir . '/' . $directory . '/PatchAvatarsTest.php');
            $this->assertStringContainsString('multipart/form-data', $code, $adapter);
        }

        $this->assertStringContainsString(
            'UploadedFile',
            (string) file_get_contents($this->workDir . '/out/PatchAvatarsTest.php'),
        );
    }

    #[Test]
    public function the_generated_multipart_request_validates_against_the_spec(): void
    {
        $spec = $this->writeInlineSpec('multipartlive', ['/avatars' => ['patch' => [
            'requestBody' => ['required' => true, 'content' => ['multipart/form-data' => [
                'schema' => [
                    'type' => 'object',
                    'required' => ['avatar'],
                    'properties' => ['avatar' => ['type' => 'string']],
                ],
                'example' => ['avatar' => 'binary'],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=symfony',
            '--output-dir=' . $this->workDir . '/out',
        ]));
        $code = (string) file_get_contents($this->workDir . '/out/PatchAvatarsTest.php');

        // Build the request exactly as the stub does, then run it through the
        // real request validator: the media type the stub declares must be the
        // one the spec's requestBody defines.
        $this->assertStringContainsString("'CONTENT_TYPE' => 'multipart/form-data',", $code);
        $this->assertStringContainsString('parameters: [', $code);

        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiRequestValidator())->validate(
            'multipartlive',
            'PATCH',
            '/avatars',
            [],
            ['Content-Type' => 'multipart/form-data'],
            DecodedBody::present(['avatar' => 'binary']),
            'multipart/form-data',
        );

        $this->assertTrue($result->isValid(), $result->errorMessage());

        // The urlencoded default Request::create() would have applied is not
        // in the spec, so it must not validate — proving the assertion above
        // is not passing for an unrelated reason.
        $wrongMediaType = (new OpenApiRequestValidator())->validate(
            'multipartlive',
            'PATCH',
            '/avatars',
            [],
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            DecodedBody::present(['avatar' => 'binary']),
            'application/x-www-form-urlencoded',
        );

        $this->assertFalse($wrongMediaType->isValid());
    }

    #[Test]
    public function a_media_type_that_merely_contains_json_is_not_treated_as_json(): void
    {
        // ContentTypeMatcher::isJsonContentType() reads application/json and
        // +json suffixes only; a substring test would send postJson() here and
        // the request would go out as application/json.
        $spec = $this->writeInlineSpec('notjson', ['/things' => ['post' => [
            'requestBody' => ['content' => ['application/notjson' => [
                'schema' => ['type' => 'object'],
                'example' => ['a' => 1],
            ]]],
            'responses' => ['201' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $code = (string) file_get_contents($this->workDir . '/out/PostThingsTest.php');
        $this->assertStringNotContainsString('postJson', $code);
        $this->assertStringContainsString("'Content-Type' => 'application/notjson',", $code);
    }

    #[Test]
    public function a_json_suffix_media_type_is_sent_under_its_declared_content_type(): void
    {
        $spec = $this->writeInlineSpec('vendorjson', ['/things' => ['post' => [
            'requestBody' => ['required' => true, 'content' => ['application/vnd.acme+json' => [
                'schema' => ['type' => 'object'],
                'example' => ['a' => 1],
            ]]],
            'responses' => ['201' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // postJson() defaults to application/json. RequestBodyValidator treats
        // JSON media types as interchangeable, so that already validated — but
        // the stub should still say what the spec says, so the request it
        // documents is one a real client would send.
        $code = (string) file_get_contents($this->workDir . '/out/PostThingsTest.php');
        $this->assertStringContainsString('postJson', $code);
        $this->assertStringContainsString("'Content-Type' => 'application/vnd.acme+json',", $code);

        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiRequestValidator())->validate(
            'vendorjson',
            'POST',
            '/things',
            [],
            ['Content-Type' => 'application/vnd.acme+json'],
            DecodedBody::present(['a' => 1]),
            'application/vnd.acme+json',
        );
        $this->assertTrue($result->isValid(), $result->errorMessage());
    }

    #[Test]
    public function a_wildcard_request_media_type_is_sent_as_a_concrete_one(): void
    {
        $spec = $this->writeInlineSpec('wildcard', ['/things' => ['post' => [
            'requestBody' => ['content' => ['application/*' => [
                'schema' => ['type' => 'object'],
                'example' => ['a' => 1],
            ]]],
            'responses' => ['201' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // `application/*` is a spec range key, not something a client can put
        // on the wire; findContentTypeKey() matches application/json to it.
        $code = (string) file_get_contents($this->workDir . '/out/PostThingsTest.php');
        $this->assertStringNotContainsString('application/*', $code);
        $this->assertStringContainsString("'Content-Type' => 'application/json',", $code);
    }

    #[Test]
    public function a_wildcard_response_media_type_is_validated_as_a_concrete_one(): void
    {
        $spec = $this->writeInlineSpec('respwildcard', ['/things' => ['get' => ['responses' => ['200' => [
            'content' => ['application/*' => ['schema' => [
                'type' => 'object',
                'required' => ['a'],
                'properties' => ['a' => ['type' => 'integer']],
            ]]],
        ]]]]]);

        foreach (['phpunit' => 'out', 'symfony' => 'sym'] as $adapter => $directory) {
            $this->command()->run(StubsCommand::parseArgv([
                '--spec=' . $spec,
                '--adapter=' . $adapter,
                '--output-dir=' . $this->workDir . '/' . $directory,
            ]));
            $code = (string) file_get_contents($this->workDir . '/' . $directory . '/GetThingsTest.php');
            $this->assertStringNotContainsString("'application/*'", $code, $adapter);
            $this->assertStringContainsString("'application/json'", $code, $adapter);
            // The declared key still names the test, so it maps back to the
            // coverage tuple it is meant to close.
            $this->assertStringContainsString('application/*', $code, $adapter);
        }

        // A range Content-Type makes the validator read the body as non-JSON
        // and skip the schema, so a violating body would pass.
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
        $this->assertTrue(
            $validator->validate('respwildcard', 'GET', '/things', 200, DecodedBody::present(['a' => 'WRONG']), 'application/*')->isValid(),
        );
        $this->assertFalse(
            $validator->validate('respwildcard', 'GET', '/things', 200, DecodedBody::present(['a' => 'WRONG']), 'application/json')->isValid(),
        );
    }

    #[Test]
    public function a_range_response_key_shadowed_by_a_json_sibling_is_reported_not_stubbed(): void
    {
        $spec = $this->writeInlineSpec('siblings', ['/things' => ['get' => ['responses' => ['200' => [
            'content' => [
                'application/json' => ['schema' => ['type' => 'object', 'required' => ['exact'], 'properties' => ['exact' => ['type' => 'integer']]]],
                'application/*' => ['schema' => ['type' => 'object', 'required' => ['range'], 'properties' => ['range' => ['type' => 'integer']]]],
            ],
        ]]]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));
        $code = (string) file_get_contents($this->workDir . '/out/GetThingsTest.php');

        // findJsonContentTypeForResponse() takes an exact match first and
        // otherwise the first literal JSON entry, so no Content-Type can ever
        // select the range. Stubbing it would validate the sibling's schema
        // and leave its own tuple uncovered, so it is reported instead.
        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $this->assertSame(1, substr_count($code, 'public function test_'));
        $this->assertStringContainsString("'application/json',", $code);
        $this->assertStringContainsString('no status code and media type select', $this->stdout);
        $this->assertStringContainsString('GET /things  200 application/*', $this->stdout);

        // Pin the resolver behaviour the decision rests on.
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
        foreach (['application/json', 'application/vnd.acme+json'] as $contentType) {
            $this->assertTrue(
                $validator->validate('siblings', 'GET', '/things', 200, DecodedBody::present(['exact' => 1]), $contentType)->isValid(),
                $contentType,
            );
            $this->assertFalse(
                $validator->validate('siblings', 'GET', '/things', 200, DecodedBody::present(['range' => 1]), $contentType)->isValid(),
                $contentType,
            );
        }
    }

    #[Test]
    public function json_format_lists_written_skipped_and_not_stubbed(): void
    {
        $spec = $this->writeInlineSpec('siblings', [
            '/things' => ['get' => ['responses' => ['200' => [
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object', 'required' => ['exact'], 'properties' => ['exact' => ['type' => 'integer']]]],
                    'application/*' => ['schema' => ['type' => 'object', 'required' => ['range'], 'properties' => ['range' => ['type' => 'integer']]]],
                ],
            ]]]],
            '/pets' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'array']]]]]]],
        ]);
        mkdir($this->workDir . '/out');
        file_put_contents($this->workDir . '/out/GetThingsTest.php', '<?php');

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
            '--format=json',
            '--dry-run',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $report = self::assertMatchesPublishedSchema('stubs', $this->stdout);
        $this->assertSame(['schema_version', 'tool', 'dry_run', 'output_dir', 'written', 'skipped', 'not_stubbed'], array_keys($report));
        $this->assertSame(StubsCommand::JSON_SCHEMA_VERSION, $report['schema_version']);
        $this->assertTrue($report['dry_run']);
        $this->assertSame([$this->workDir . '/out/GetPetsTest.php'], $report['written']);
        $this->assertSame([$this->workDir . '/out/GetThingsTest.php'], $report['skipped']);
        $this->assertSame([['reason' => 'unreachable', 'detail' => 'GET /things  200 application/*']], $report['not_stubbed']);
        $this->assertSame(['GetThingsTest.php'], $this->generatedFiles());
    }

    #[Test]
    public function json_format_when_nothing_is_left_to_stub(): void
    {
        $coverage = $this->writeCoverage([
            'GET /pets' => [['200', 'application/json', 'validated']],
            'POST /pets' => [['201', 'application/json', 'validated']],
        ]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(),
            '--coverage=' . $coverage,
            '--format=json',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $report = self::assertMatchesPublishedSchema('stubs', $this->stdout);
        $this->assertSame([], $report['written']);
        $this->assertSame([], $report['skipped']);
    }

    #[Test]
    public function unsupported_format_is_a_usage_error(): void
    {
        $this->assertSame(
            StubsCommand::EXIT_USAGE,
            $this->command()->run(StubsCommand::parseArgv(['--spec=x.json', '--format=yaml'])),
        );
        $this->assertStringContainsString('[Gesso] Unsupported --format=yaml.', $this->stderr);
    }

    #[Test]
    public function output_file_receives_the_same_bytes_as_stdout(): void
    {
        $spec = $this->writeSpec();
        $argv = ['--spec=' . $spec, '--output-dir=' . $this->workDir . '/out', '--dry-run'];

        $this->assertSame(StubsCommand::EXIT_OK, $this->command()->run(StubsCommand::parseArgv($argv)));
        $expected = $this->stdout;

        $this->stdout = '';
        $file = $this->workDir . '/summary.txt';
        $this->assertSame(StubsCommand::EXIT_OK, $this->command()->run(StubsCommand::parseArgv([...$argv, '--output-file=' . $file])));
        $this->assertSame('', $this->stdout);
        $this->assertSame($expected, file_get_contents($file));
    }

    #[Test]
    public function a_schema_less_range_shadowed_by_a_json_sibling_is_stubbed_as_a_non_json_type(): void
    {
        $spec = $this->writeInlineSpec('schemaless', ['/things' => ['get' => ['responses' => ['200' => [
            'content' => [
                'application/json' => ['schema' => ['type' => 'object', 'required' => ['exact'], 'properties' => ['exact' => ['type' => 'integer']]]],
                'application/*' => [],
            ],
        ]]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));
        $code = (string) file_get_contents($this->workDir . '/out/GetThingsTest.php');

        // The JSON resolver never selects the range past a literal JSON key,
        // but the general one matches it in its second pass — and with no
        // schema on the range, that route resolves cleanly instead of ending
        // in the "schema this engine cannot evaluate" skip. So the tuple is
        // reachable and gets a stub rather than an unreachable report.
        $this->assertSame(2, substr_count($code, 'public function test_'));
        $this->assertStringNotContainsString('not stubbed', $this->stdout);
        $this->assertStringContainsString("'application/vnd.gesso-stub',", $code);

        // Pin the resolver behaviour the decision rests on: the sent type must
        // come back as the declared key, or the stub would close the wrong
        // coverage tuple.
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiResponseValidator(new StrictRequiredTracker()))
            ->validate('schemaless', 'GET', '/things', 200, DecodedBody::present(['anything' => true]), 'application/vnd.gesso-stub');
        $this->assertTrue($result->isValid());
        $this->assertFalse($result->isSkipped());
        $this->assertSame('application/*', $result->matchedContentType());
    }

    #[Test]
    public function a_form_range_request_body_is_sent_as_the_form_type_it_covers(): void
    {
        $spec = $this->writeInlineSpec('formrange', ['/things' => ['post' => [
            'requestBody' => ['required' => true, 'content' => ['multipart/*' => [
                'schema' => ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // Forms are the one non-JSON family the request validator checks
        // against a schema, so `multipart/*` is reachable — through
        // `multipart/form-data` and nothing else.
        $this->assertSame(['PostThingsTest.php'], $this->generatedFiles());
        $this->assertStringNotContainsString('not stubbed', $this->stdout);
        $code = (string) file_get_contents($this->workDir . '/out/PostThingsTest.php');
        $this->assertStringContainsString("'Content-Type' => 'multipart/form-data',", $code);

        // Pin the runtime behaviour: the sent type must reach the range's own
        // schema, not slide past it as an unvalidated body.
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiRequestValidator())
            ->validate('formrange', 'POST', '/things', [], [], DecodedBody::present(['a' => 'not-an-integer']), 'multipart/form-data');
        $this->assertFalse($result->isValid());
    }

    #[Test]
    public function a_request_body_that_can_only_be_skipped_loses_to_one_that_validates(): void
    {
        $schema = ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]];
        $spec = $this->writeInlineSpec('skippablebody', ['/things' => ['post' => [
            'requestBody' => ['required' => true, 'content' => [
                'application/xml' => ['schema' => $schema],
                'multipart/form-data' => ['schema' => $schema],
            ]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // `application/xml` is declared first, but a non-JSON media type
        // carrying a schema validates as Skipped whatever the body is. The
        // form's schema is enforced field by field, so it wins.
        $code = (string) file_get_contents($this->workDir . '/out/PostThingsTest.php');
        $this->assertStringContainsString("'Content-Type' => 'multipart/form-data',", $code);
        $this->assertStringNotContainsString('application/xml', $code);
        $this->assertStringNotContainsString('can only validate as Skipped', $this->unwrapComments($code));

        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $validator = new OpenApiRequestValidator();
        $this->assertTrue(
            $validator->validate('skippablebody', 'POST', '/things', [], [], DecodedBody::present(['a' => 'nope']), 'application/xml')->isSkipped(),
        );
        $this->assertFalse(
            $validator->validate('skippablebody', 'POST', '/things', [], [], DecodedBody::present(['a' => 'nope']), 'multipart/form-data')->isValid(),
        );
    }

    #[Test]
    public function a_request_body_with_no_validatable_media_type_says_so_in_the_stub(): void
    {
        $spec = $this->writeInlineSpec('onlyxml', ['/things' => ['post' => [
            'requestBody' => ['required' => true, 'content' => [
                'application/xml' => ['schema' => ['type' => 'object']],
            ]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        foreach (['laravel' => 'out', 'phpunit' => 'core'] as $adapter => $directory) {
            $this->command()->run(StubsCommand::parseArgv([
                '--spec=' . $spec,
                '--adapter=' . $adapter,
                '--output-dir=' . $this->workDir . '/' . $directory,
            ]));
        }

        // With nothing better on offer the stub is still written — it exercises
        // the endpoint — but the request assertion cannot fail, so it says so.
        $this->assertStringContainsString(
            'this request body can only validate as Skipped',
            $this->unwrapComments((string) file_get_contents($this->workDir . '/out/PostThingsTest.php')),
        );
        // The core adapter never sends the body, so the note would be noise.
        $this->assertStringNotContainsString(
            'can only validate as Skipped',
            $this->unwrapComments((string) file_get_contents($this->workDir . '/core/PostThingsTest.php')),
        );
    }

    #[Test]
    public function a_range_survives_stub_media_types_the_spec_already_claims(): void
    {
        $content = ['application/json' => ['schema' => ['type' => 'object']], 'application/*' => []];
        for ($i = 0; $i < 6; $i++) {
            $content['application/vnd.gesso-stub' . ($i === 0 ? '' : (string) $i)] = [];
        }
        $spec = $this->writeInlineSpec('claimed', ['/things' => ['get' => ['responses' => ['200' => [
            'content' => $content,
        ]]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // Every substitute the generator reaches for is declared here, so a
        // fixed handful of them would report the range as unreachable — while
        // any other concrete `application/*` type selects it perfectly well.
        $this->assertStringNotContainsString('not stubbed', $this->stdout);
        $code = (string) file_get_contents($this->workDir . '/out/GetThingsTest.php');
        $this->assertSame(count($content), substr_count($code, 'public function test_'));

        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiResponseValidator(new StrictRequiredTracker()))
            ->validate('claimed', 'GET', '/things', 200, DecodedBody::present(['a' => 1]), 'application/vnd.gesso-stub6');
        $this->assertSame('application/*', $result->matchedContentType());
    }

    #[Test]
    public function the_full_wildcard_survives_sibling_type_ranges(): void
    {
        $spec = $this->writeInlineSpec('wildcards', ['/any' => ['get' => ['responses' => ['200' => ['content' => [
            'application/*' => [],
            'text/*' => [],
            '*/*' => [],
        ]]]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // `*/*` is only reached by findContentTypeKey()'s third pass, so the
        // siblings claim every `application/…` and `text/…` substitute first.
        // One more name than there are siblings does not help — the search has
        // to leave the primary type behind too.
        $this->assertStringNotContainsString('not stubbed', $this->stdout);
        $code = (string) file_get_contents($this->workDir . '/out/GetAnyTest.php');
        $this->assertSame(3, substr_count($code, 'public function test_'));
        $this->assertStringContainsString("'image/vnd.gesso-stub',", $code);

        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiResponseValidator(new StrictRequiredTracker()))
            ->validate('wildcards', 'GET', '/any', 200, DecodedBody::present(['a' => 1]), 'image/vnd.gesso-stub');
        $this->assertSame('*/*', $result->matchedContentType());
    }

    #[Test]
    public function a_response_that_can_only_be_skipped_says_so_in_the_stub(): void
    {
        $spec = $this->writeInlineSpec('streaming', ['/events' => ['get' => ['responses' => ['200' => ['content' => [
            'application/jsonl' => ['itemSchema' => ['type' => 'object']],
        ]]]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // The generated assertion is isValid(), which a Skipped result
        // satisfies — so the stub would otherwise read as finished while
        // coverage keeps reporting the tuple as skipped, never validated.
        $this->assertStringContainsString(
            'the spec declares `itemSchema` here, and its items are validated only for a JSON Lines, JSON text '
            . 'sequence or server-sent events body in an OpenAPI 3.2 document, so this response can only validate as Skipped',
            $this->unwrapComments((string) file_get_contents($this->workDir . '/out/GetEventsTest.php')),
        );

        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiResponseValidator(new StrictRequiredTracker()))
            ->validate('streaming', 'GET', '/events', 200, DecodedBody::present(['a' => 1]), 'application/jsonl');
        $this->assertTrue($result->isSkipped());
    }

    #[Test]
    public function a_symfony_stub_sends_a_stream_example_raw(): void
    {
        file_put_contents($this->workDir . '/stream32.json', json_encode([
            'openapi' => '3.2.0',
            'info' => ['title' => 'stream32', 'version' => '1.0.0'],
            'paths' => ['/logs' => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => [
                'application/jsonl' => ['itemSchema' => ['type' => 'object', 'required' => ['id']], 'example' => "{\"id\":1}\n{\"id\":2}\n"],
            ]]]]]],
        ], JSON_THROW_ON_ERROR));

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->workDir . '/stream32.json',
            '--adapter=symfony',
            '--output-dir=' . $this->workDir . '/out',
        ]));
        $code = (string) file_get_contents($this->workDir . '/out/GetLogsTest.php');

        $this->assertStringContainsString('"{\\"id\\":1}\\n{\\"id\\":2}\\n",', $code);
        $this->assertStringNotContainsString('itemSchema', $this->unwrapComments($code), 'the raw example gets a verdict');
    }

    #[Test]
    public function an_unsendable_request_body_does_not_block_the_response_only_adapter(): void
    {
        $spec = $this->writeInlineSpec('unsendable', ['/things' => ['post' => [
            // Nothing validates against `text/*`: findJsonContentType() only
            // falls back to `application/*`, so no JSON type selects it, and
            // the form types the non-JSON route can still check are not
            // covered by a `text` range either.
            'requestBody' => ['required' => true, 'content' => ['text/*' => ['schema' => ['type' => 'object']]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        foreach (['phpunit' => 'out', 'laravel' => 'lar'] as $adapter => $directory) {
            $this->command()->run(StubsCommand::parseArgv([
                '--spec=' . $spec,
                '--adapter=' . $adapter,
                '--output-dir=' . $this->workDir . '/' . $directory,
            ]));
        }

        // The core adapter validates responses only and never builds a
        // request, so an unsendable requestBody cannot cost it an operation.
        $this->assertFileExists($this->workDir . '/out/PostThingsTest.php');
        $this->assertFileDoesNotExist($this->workDir . '/lar/PostThingsTest.php');
        $this->assertStringContainsString(
            'its required body declares no media type a client could send',
            $this->stdout,
        );
    }

    #[Test]
    public function an_optional_custom_method_multipart_body_is_stubbed_without_one(): void
    {
        $spec = $this->writeInlineSpec('optionalmultipart', ['/things' => ['additionalOperations' => ['COPY' => [
            'requestBody' => ['content' => ['multipart/form-data' => [
                'schema' => ['type' => 'object'],
                'example' => ['avatar' => 'bytes'],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // The body is optional, so omitting it is a valid request — rejecting
        // the whole operation would lose a stubbable response.
        $this->assertSame(['CopyThingsTest.php'], $this->generatedFiles());
        $this->assertStringNotContainsString('not stubbed for this adapter', $this->stdout);
        $this->assertStringNotContainsString('$payload', (string) file_get_contents($this->workDir . '/out/CopyThingsTest.php'));
    }

    #[Test]
    public function a_custom_method_falls_back_to_the_form_media_type_it_can_send(): void
    {
        $spec = $this->writeInlineSpec('altmedia', ['/things' => ['additionalOperations' => ['COPY' => [
            'requestBody' => ['required' => true, 'content' => [
                'multipart/form-data' => ['schema' => ['type' => 'object'], 'example' => ['a' => 'x']],
                'application/x-www-form-urlencoded' => ['schema' => ['type' => 'object'], 'example' => ['a' => 'x']],
            ]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // multipart is unbuildable for COPY, but urlencoded is declared too.
        $this->assertSame(['CopyThingsTest.php'], $this->generatedFiles());
        $code = (string) file_get_contents($this->workDir . '/out/CopyThingsTest.php');
        $this->assertStringContainsString("'Content-Type' => 'application/x-www-form-urlencoded',", $code);
        $this->assertStringNotContainsString('multipart', $code);
    }

    #[Test]
    public function a_custom_method_multipart_body_is_reported_instead_of_stubbed(): void
    {
        $spec = $this->writeInlineSpec('custommultipart', ['/things' => ['additionalOperations' => ['COPY' => [
            'requestBody' => ['required' => true, 'content' => ['multipart/form-data' => [
                'schema' => ['type' => 'object'],
                'example' => ['avatar' => 'bytes'],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]]);

        foreach (['laravel', 'symfony', 'pest'] as $adapter) {
            $this->stdout = '';
            $exit = $this->command()->run(StubsCommand::parseArgv([
                '--spec=' . $spec,
                '--adapter=' . $adapter,
                '--output-dir=' . $this->workDir . '/' . $adapter,
            ]));

            // Neither bag can be populated for a custom-method multipart body,
            // so no stub is written rather than one whose requestBody silently
            // validates as Skipped.
            $this->assertSame(StubsCommand::EXIT_OK, $exit, $adapter);
            $this->assertSame([], $this->generatedFiles($adapter), $adapter);
            $this->assertStringContainsString('not stubbed for this adapter', $this->stdout, $adapter);
            $this->assertStringContainsString('COPY /things', $this->stdout, $adapter);
        }

        // The core adapter only validates responses, so it is unaffected.
        $this->stdout = '';
        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=phpunit',
            '--output-dir=' . $this->workDir . '/core',
        ]));
        $this->assertSame(['CopyThingsTest.php'], $this->generatedFiles('core'));
        $this->assertStringNotContainsString('not stubbed for this adapter', $this->stdout);
    }

    #[Test]
    public function a_custom_method_form_body_is_sent_as_raw_urlencoded_bytes(): void
    {
        $spec = $this->writeInlineSpec('customform', ['/things' => ['additionalOperations' => ['COPY' => [
            'requestBody' => ['required' => true, 'content' => ['application/x-www-form-urlencoded' => [
                'schema' => ['type' => 'object'],
                'example' => ['name' => 'a b'],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]]);

        foreach (['laravel' => 'out', 'symfony' => 'sym'] as $adapter => $directory) {
            $this->command()->run(StubsCommand::parseArgv([
                '--spec=' . $spec,
                '--adapter=' . $adapter,
                '--output-dir=' . $this->workDir . '/' . $directory,
            ]));
            $code = (string) file_get_contents($this->workDir . '/' . $directory . '/CopyThingsTest.php');
            // Request::create() routes the parameters argument to the query bag
            // for a non-standard method, so the fields have to be raw bytes
            // FormBodyDecoder::toFieldMap() can parse_str() back.
            $this->assertStringContainsString('name=a+b', $code, $adapter);
            $this->assertStringNotContainsString('parameters:', $code, $adapter);
            $this->assertStringNotContainsString('{"name"', $code, $adapter);
        }
    }

    #[Test]
    public function request_create_confirms_a_custom_method_drops_parameters_from_the_body(): void
    {
        // Pins the framework behaviour the stub works around: if this ever
        // changes, the raw-body detour above can be dropped.
        $standard = SymfonyRequest::create('/things', 'POST', ['name' => 'a']);
        $custom = SymfonyRequest::create('/things', 'COPY', ['name' => 'a']);

        $this->assertSame(['name' => 'a'], $standard->request->all());
        $this->assertSame([], $custom->request->all());
        $this->assertSame(['name' => 'a'], $custom->query->all());
    }

    #[Test]
    public function the_symfony_adapter_puts_a_form_body_in_the_parameter_bag(): void
    {
        $spec = $this->writeInlineSpec('symfonyform', ['/login' => ['post' => [
            'requestBody' => ['content' => ['application/x-www-form-urlencoded' => [
                'schema' => ['type' => 'object'],
                'example' => ['username' => 'alice'],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=symfony',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // HttpFoundationFormBody reads $request->request->all(), which
        // Request::create only fills from its parameters argument.
        $code = (string) file_get_contents($this->workDir . '/out/PostLoginTest.php');
        $this->assertStringContainsString('parameters: [', $code);
        $this->assertStringNotContainsString('content: \'{"username"', $code);
    }

    /**
     * @param array<string, mixed> $bodySchemaExample
     * @param array<string, mixed> $parameterSchemaExample
     */
    #[Test]
    #[DataProvider('provideA_schema_level_example_fills_the_request_when_the_media_type_has_noneCases')]
    public function a_schema_level_example_fills_the_request_when_the_media_type_has_none(
        string $openapi,
        array $bodySchemaExample,
        array $parameterSchemaExample,
        ?string $name,
        string $limit,
    ): void {
        $spec = $this->writeInlineSpec('schemaexample', ['/pets' => ['post' => [
            'parameters' => [['name' => 'limit', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer'] + $parameterSchemaExample]],
            'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object'] + $bodySchemaExample]]],
            'responses' => ['201' => ['description' => 'Created']],
        ]]]);
        $document = json_decode((string) file_get_contents($spec), true, flags: JSON_THROW_ON_ERROR);
        $document['openapi'] = $openapi;
        file_put_contents($spec, json_encode($document, JSON_THROW_ON_ERROR));

        $this->assertSame(0, $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec, '--adapter=laravel', '--output-dir=' . $this->workDir . '/out',
        ])));

        $code = (string) file_get_contents($this->workDir . '/out/PostPetsTest.php');
        $this->assertStringContainsString("'/pets?limit={$limit}'", $code);
        if ($name === null) {
            $this->assertStringContainsString("\$payload = '{}';", $code);
        } else {
            $this->assertStringContainsString("'name' => '{$name}'", $code);
        }
    }

    #[Test]
    public function a_media_type_example_outranks_its_schema_example(): void
    {
        $spec = $this->writeInlineSpec('mediaexample', ['/pets' => ['post' => [
            'parameters' => [['name' => 'limit', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer', 'example' => 25], 'example' => 10]],
            'requestBody' => ['content' => ['application/json' => [
                'schema' => ['type' => 'object', 'example' => ['name' => 'Rex']],
                'examples' => ['fido' => ['value' => ['name' => 'Fido']], 'rex' => ['value' => ['name' => 'Rex']]],
            ]]],
            'responses' => ['201' => ['description' => 'Created']],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec, '--adapter=laravel', '--output-dir=' . $this->workDir . '/out',
        ]));

        $code = (string) file_get_contents($this->workDir . '/out/PostPetsTest.php');
        $this->assertStringContainsString("'/pets?limit=10'", $code);
        $this->assertStringContainsString("'name' => 'Fido'", $code);
        $this->assertStringNotContainsString('Rex', $code);
    }

    #[Test]
    public function a_specification_extension_is_not_treated_as_a_response(): void
    {
        $spec = $this->writeInlineSpec('extensions', ['/pets' => ['get' => ['responses' => [
            '200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            'x-doc' => ['owner' => 'team'],
        ]]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $this->assertStringNotContainsString('x-doc', $this->stdout);
        $this->assertStringNotContainsString('x-doc', (string) file_get_contents($this->workDir . '/out/GetPetsTest.php'));
    }

    #[Test]
    public function a_malformed_status_key_does_not_take_the_valid_ones_with_it(): void
    {
        $spec = $this->writeInlineSpec('malformed', ['/pets' => ['get' => ['responses' => [
            '200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            '20x' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
        ]]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        // The valid 200 is still stubbed; the typo is reported as malformed
        // rather than silently making the whole operation unreachable.
        $code = (string) file_get_contents($this->workDir . '/out/GetPetsTest.php');
        $this->assertStringContainsString('test_get_pets_200_application_json', $code);
        $this->assertStringNotContainsString('20x', $code);
        $this->assertStringContainsString('not an HTTP status, a range, or `default`', $this->stdout);
        $this->assertStringContainsString('GET /pets  20x application/json', $this->stdout);
    }

    #[Test]
    public function each_response_media_type_asks_for_its_own_content_type(): void
    {
        $spec = $this->writeInlineSpec('negotiated', ['/pets' => ['get' => ['responses' => ['200' => ['content' => [
            'application/json' => ['schema' => ['type' => 'object']],
            'application/xml' => ['schema' => ['type' => 'object']],
        ]]]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        // getJson() pins Accept: application/json, so without an explicit
        // Accept both tests would resolve to the same response.
        $code = (string) file_get_contents($this->workDir . '/out/GetPetsTest.php');
        $this->assertStringContainsString("'Accept' => 'application/json',", $code);
        $this->assertStringContainsString("'Accept' => 'application/xml',", $code);
    }

    #[Test]
    public function a_range_key_avoids_the_status_an_exact_key_already_claims(): void
    {
        $spec = $this->writeInlineSpec('ranges', ['/pets' => ['get' => ['responses' => [
            '400' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            '4XX' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            'default' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
        ]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $code = (string) file_get_contents($this->workDir . '/out/GetPetsTest.php');
        // The resolver prefers exact over range over default, so 4XX must not
        // reuse 400 and default must avoid the whole 4xx class.
        $this->assertStringContainsString('The spec declares `4XX`; this stub exercises 401.', $code);
        $this->assertStringContainsString('The spec declares `default`; this stub exercises 100.', $code);
        $this->assertSame(1, substr_count($code, "            400,\n"));
    }

    #[Test]
    public function a_response_key_no_status_can_reach_is_reported_instead_of_stubbed(): void
    {
        $responses = ['4XX' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]];
        for ($status = 400; $status <= 499; $status++) {
            $responses[(string) $status] = ['content' => ['application/json' => ['schema' => ['type' => 'object']]]];
        }
        $spec = $this->writeInlineSpec('exhausted', ['/pets' => ['get' => ['responses' => $responses]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $this->assertStringContainsString('1 declared response was not stubbed', $this->stdout);
        $this->assertStringContainsString('GET /pets  4XX application/json', $this->stdout);
        $this->assertStringNotContainsString('4XX', (string) file_get_contents($this->workDir . '/out/GetPetsTest.php'));
    }

    #[Test]
    public function a_non_array_or_non_json_request_body_uses_the_raw_call(): void
    {
        $spec = $this->writeInlineSpec('rawbody', ['/pets' => ['post' => [
            'requestBody' => ['content' => ['application/xml' => [
                'schema' => ['type' => 'string'],
                'example' => '<pet name="Fido"/>',
            ]]],
            'responses' => ['201' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $code = (string) file_get_contents($this->workDir . '/out/PostPetsTest.php');
        // postJson() would json_encode a scalar and send it as application/json.
        $this->assertStringNotContainsString('postJson', $code);
        $this->assertStringContainsString('$this->call(', $code);
        $this->assertStringContainsString("'Content-Type' => 'application/xml',", $code);
        $this->assertStringContainsString('transformHeadersToServerVars', $code);
        // The XML example is already the wire body; JSON-encoding it would
        // send the quoted string "<pet name=\"Fido\"/>" instead.
        $this->assertStringContainsString('$payload = \'<pet name="Fido"/>\';', $code);
    }

    #[Test]
    public function a_summary_cannot_terminate_the_generated_docblock(): void
    {
        $spec = $this->writeInlineSpec('comment', ['/pets' => ['get' => [
            'summary' => "Ends the comment */ and\ncontinues on a new line",
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $file = $this->workDir . '/out/GetPetsTest.php';
        $code = (string) file_get_contents($file);
        $this->assertStringContainsString('*\\/', $code);
        $this->assertStringContainsString(' * continues on a new line', $code);
        $this->assertSame(0, $this->lint($file));
    }

    #[Test]
    public function a_header_name_cannot_break_out_of_its_line_comment(): void
    {
        $spec = $this->writeInlineSpec('headercomment', ['/pets' => ['get' => [
            'parameters' => [[
                'name' => "X\r\n}}system('id');?>class Q{function f(){//",
                'in' => 'header',
                'required' => true,
                'schema' => ['type' => 'string'],
            ]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $file = $this->workDir . '/out/GetPetsTest.php';
        $code = (string) file_get_contents($file);
        // The payload is valid PHP once it escapes, so lint alone would pass:
        // pin that it stays on the comment line instead.
        $this->assertStringContainsString("// Required request headers: X  }}system('id');? >class Q{function f(){//.\n", $code);
        $this->assertStringNotContainsString("\r", $code);
        $this->assertStringNotContainsString('?>', $code);
        $this->assertSame(0, $this->lint($file));
    }

    #[Test]
    public function a_custom_method_key_cannot_break_out_of_its_line_comment(): void
    {
        // No `/` in the key: it also names the generated file.
        $spec = $this->writeInlineSpec('methodcomment', ['/things' => ['additionalOperations' => ["COPY\r\n}}system('id');?>#" => [
            'requestBody' => ['required' => true, 'content' => ['application/x-www-form-urlencoded' => [
                'schema' => ['type' => 'object'],
                'example' => ['name' => 'a'],
            ]]],
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]]]]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $files = $this->generatedFiles();
        $this->assertCount(1, $files);
        $code = (string) file_get_contents($this->workDir . '/out/' . $files[0]);
        $this->assertStringContainsString("// to the query bag for COPY  }}system('id');? >#, so they would never reach the body.\n", $code);
    }

    #[DataProvider('provideA_custom_method_key_cannot_inject_code_into_the_class_declarationCases')]
    #[Test]
    public function a_custom_method_key_cannot_inject_code_into_the_class_declaration(string $adapter): void
    {
        $operation = ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]]];
        $spec = $this->writeInlineSpec('classinject', ['/things' => ['additionalOperations' => [
            "X{};print('review_marker');class Y" => $operation,
            'VERSION-CONTROL' => $operation,
            '1X' => $operation,
        ]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=' . $adapter,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $this->assertSame(
            ['Operation1xThingsTest.php', 'VersionControlThingsTest.php', 'XPrintReviewMarkerClassYThingsTest.php'],
            $this->generatedFiles(),
        );
        foreach ($this->generatedFiles() as $file) {
            $code = (string) file_get_contents($this->workDir . '/out/' . $file);
            $this->assertMatchesRegularExpression('/^final class ' . substr($file, 0, -4) . ' extends \\w+$/m', $code);
            $this->assertSame(0, $this->lint($this->workDir . '/out/' . $file));
        }
    }

    #[Test]
    public function class_names_differing_only_in_case_are_disambiguated(): void
    {
        $operation = ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]]];
        $spec = $this->writeInlineSpec('casecollide', ['/things' => ['additionalOperations' => [
            'VERSION-CONTROL' => $operation,
            'VERSIONCONTROL' => $operation,
        ]]]);

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_OK, $exit);
        $files = $this->generatedFiles();
        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $this->assertMatchesRegularExpression('/^Version[Cc]ontrolThings[0-9a-f]{7}Test\.php$/i', $file);
        }
        $this->assertNotSame(strtolower($files[0]), strtolower($files[1]));
    }

    #[Test]
    public function a_shadowing_entry_document_is_rejected(): void
    {
        // The loader resolves a name and searches .json before .yaml, so
        // stubbing the requested YAML would silently use the JSON instead.
        $this->writeInlineSpec('petstore', ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]]);
        file_put_contents($this->workDir . '/petstore.yaml', "openapi: 3.0.3\n");

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->workDir . '/petstore.yaml',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertSame(StubsCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('selects', $this->stderr);
        $this->assertStringContainsString('petstore.json', $this->stderr);
    }

    #[Test]
    public function pest_stubs_default_into_the_laravel_harness_directory(): void
    {
        // Pest generates Laravel HTTP calls, which only work where the
        // project's uses(TestCase::class, ...)->in('Feature') binding reaches.
        $this->assertSame('tests/Feature/Contract', StubRenderer::DEFAULT_OUTPUT_DIRS['pest']);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(),
            '--adapter=pest',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $stub = (string) file_get_contents($this->workDir . '/out/GetPetsTest.php');
        $this->assertStringContainsString('uses(TestCase::class, ValidatesOpenApiSchema::class)', $stub);
        $this->assertStringContainsString('expect($response)->toMatchOpenApiResponse(', $stub);
    }

    #[Test]
    public function fills_path_parameters_required_query_and_headers_from_the_spec(): void
    {
        $spec = $this->workDir . '/params.json';
        file_put_contents($spec, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Params', 'version' => '1.0.0'],
            'paths' => [
                '/pets/{petId}' => [
                    'get' => [
                        'parameters' => [
                            ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                            ['name' => 'limit', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
                            ['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'X-Tenant', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string'], 'example' => 'acme'],
                        ],
                        'responses' => [
                            '200' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $code = (string) file_get_contents($this->workDir . '/out/GetPetsPetIdTest.php');
        $this->assertStringContainsString("'/pets/1?limit=1'", $code);
        $this->assertStringContainsString("'X-Tenant' => 'acme'", $code);
        // Optional query parameters are not invented into the request line.
        $this->assertStringNotContainsString('cursor', $code);
    }

    #[Test]
    public function a_response_without_content_stubs_a_single_no_content_test(): void
    {
        $spec = $this->workDir . '/nocontent.json';
        file_put_contents($spec, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'No content', 'version' => '1.0.0'],
            'paths' => ['/pets/{petId}' => ['delete' => ['responses' => ['204' => ['description' => 'gone']]]]],
        ], JSON_THROW_ON_ERROR));

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $code = (string) file_get_contents($this->workDir . '/out/DeletePetsPetIdTest.php');
        $this->assertStringContainsString('test_delete_pets_pet_id_204_no_content', $code);
        // The core validator takes an absent body and no content type for a 204.
        $this->assertStringContainsString("            204,\n            DecodedBody::absent(),\n        );", $code);
        $this->assertGeneratedTestPasses($this->workDir . '/out/DeletePetsPetIdTest.php');
    }

    #[Test]
    public function a_range_status_key_is_exercised_as_a_concrete_code(): void
    {
        $spec = $this->workDir . '/range.json';
        file_put_contents($spec, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Range', 'version' => '1.0.0'],
            'paths' => ['/pets' => ['get' => ['responses' => [
                '4XX' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            ]]]],
        ], JSON_THROW_ON_ERROR));

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $code = (string) file_get_contents($this->workDir . '/out/GetPetsTest.php');
        $this->assertStringContainsString('The spec declares `4XX`; this stub exercises 400.', $code);
        $this->assertStringContainsString('            400,', $code);
    }

    #[Test]
    public function object_and_array_stub_bodies_retain_their_wire_shapes(): void
    {
        file_put_contents($this->workDir . '/literal-examples.json', '{"Empty":{"value":{}}}');
        foreach ([
            'object-placeholder' => ['schema' => ['type' => 'object']],
            'array-placeholder' => ['schema' => ['type' => 'array']],
            'object-example' => ['schema' => ['type' => 'object'], 'example' => new stdClass()],
            'array-example' => ['schema' => ['type' => 'array'], 'example' => []],
            'nested-example' => ['schema' => ['type' => 'object'], 'example' => ['nested' => new stdClass(), 'list' => [new stdClass()]]],
            'named-example' => ['schema' => ['type' => 'object'], 'examples' => ['empty' => ['value' => new stdClass()]]],
            'referenced-example' => ['schema' => ['type' => 'object'], 'examples' => ['empty' => ['$ref' => './literal-examples.json#/Empty']]],
        ] as $name => $media) {
            $spec = $this->writeInlineSpec($name, ['/body' => ['post' => [
                'requestBody' => ['required' => true, 'content' => ['application/json' => $media]],
                'responses' => ['200' => ['content' => ['application/json' => $media]]],
            ]]]);
            foreach (StubRenderer::ADAPTERS as $adapter) {
                $output = $this->workDir . '/' . $name . '-' . $adapter;
                $this->assertSame(0, $this->command()->run(StubsCommand::parseArgv([
                    '--spec=' . $spec, '--adapter=' . $adapter, '--output-dir=' . $output,
                ])), $this->stderr);
                $files = array_values(array_filter(scandir($output) ?: [], static fn(string $file): bool => str_contains($file, '.php')));
                $this->assertCount(1, $files);
                $this->assertSame(0, $this->lint($output . '/' . $files[0]));
                $code = (string) file_get_contents($output . '/' . $files[0]);
                if ($name === 'object-placeholder' || $name === 'object-example' || $name === 'named-example') {
                    $this->assertStringContainsString($adapter === 'phpunit' ? '(object) []' : "'{}'", $code);
                }
                if ($adapter === 'phpunit' || $adapter === 'symfony') {
                    $this->assertGeneratedTestPasses($output . '/' . $files[0]);
                }
            }
            OpenApiSpecLoader::reset();
            OpenApiSpecLoader::configure($this->workDir);
            $plans = (new StubGenerator())->plan(OpenApiSpecLoader::load($name), null);
            $wire = json_encode($plans[0]['request_candidates'][0]['body'], JSON_THROW_ON_ERROR);
            $body = HttpFoundationBody::json($wire, 'application/json');
            $request = (new OpenApiRequestValidator())->validate($name, 'POST', '/body', [], [], $body, 'application/json');
            $this->assertTrue($request->isValid(), $request->errorMessage());
            if ($name === 'nested-example') {
                $this->assertSame('{"nested":{},"list":[{}]}', $wire);
            }
        }
    }

    #[Test]
    public function a_response_example_becomes_the_stubbed_body(): void
    {
        $spec = $this->workDir . '/example.json';
        file_put_contents($spec, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Example', 'version' => '1.0.0'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => [
                'schema' => ['type' => 'array'],
                'example' => [['id' => 1, 'name' => 'Fido']],
            ]]]]]]],
        ], JSON_THROW_ON_ERROR));

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $code = (string) file_get_contents($this->workDir . '/out/GetPetsTest.php');
        $this->assertStringContainsString("'id' => 1,", $code);
        $this->assertStringContainsString("'name' => 'Fido',", $code);
    }

    #[Test]
    public function rejects_a_coverage_document_written_by_another_schema_version(): void
    {
        $coverage = $this->workDir . '/coverage.json';
        file_put_contents($coverage, json_encode(['schema_version' => 1, 'specs' => []], JSON_THROW_ON_ERROR));

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(),
            '--coverage=' . $coverage,
        ]));

        $this->assertSame(StubsCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('Unsupported coverage schema_version', $this->stderr);
    }

    #[Test]
    public function names_the_available_specs_when_the_coverage_document_has_no_matching_entry(): void
    {
        $coverage = $this->workDir . '/coverage.json';
        file_put_contents($coverage, json_encode([
            'schema_version' => 3,
            'specs' => ['front' => ['endpoints' => []]],
        ], JSON_THROW_ON_ERROR));

        $exit = $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(),
            '--coverage=' . $coverage,
        ]));

        $this->assertSame(StubsCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('Available: front', $this->stderr);
    }

    #[Test]
    #[DataProvider('provideRequest_prefix_changes_only_the_generated_request_targetCases')]
    public function request_prefix_changes_only_the_generated_request_target(string $adapter, string $prefix, string $normalized): void
    {
        $operation = [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'example' => 7],
                ['name' => 'q', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string'], 'example' => 'red fox'],
            ],
            'responses' => ['200' => ['description' => 'OK'], '404' => ['description' => 'Missing']],
        ];
        $rootOperation = $operation;
        $rootOperation['parameters'] = [$operation['parameters'][1]];
        $spec = $this->writeInlineSpec('petstore', ['/pets/{id}' => ['get' => $operation], '/' => ['get' => $rootOperation]]);
        $document = json_decode((string) file_get_contents($spec), true, flags: JSON_THROW_ON_ERROR);
        $document['servers'] = [['url' => 'https://example.test/published-api']];
        file_put_contents($spec, json_encode($document, JSON_THROW_ON_ERROR));
        $coverage = $this->writeCoverage([
            'GET /pets/{id}' => [['200', '*', 'validated'], ['404', '*', 'uncovered']],
            'GET /' => [['200', '*', 'validated'], ['404', '*', 'uncovered']],
        ]);
        $arguments = ['--spec=' . $spec, '--coverage=' . $coverage, '--adapter=' . $adapter];
        $this->assertSame(0, $this->command()->run(StubsCommand::parseArgv([
            ...$arguments, '--output-dir=' . $this->workDir . '/before',
        ])));
        $this->assertSame(0, $this->command()->run(StubsCommand::parseArgv([
            ...$arguments, '--output-dir=' . $this->workDir . '/out', '--request-prefix=' . $prefix,
        ])));
        $this->assertSame($this->generatedFiles('before'), $this->generatedFiles());
        foreach (['GetPetsIdTest.php' => '/pets/7?q=red%20fox', 'GetTest.php' => '/?q=red%20fox'] as $file => $target) {
            $before = (string) file_get_contents($this->workDir . '/before/' . $file);
            $this->assertStringContainsString(var_export($target, true), $before);
            $this->assertSame(
                str_replace(var_export($target, true), var_export($normalized . $target, true), $before),
                file_get_contents($this->workDir . '/out/' . $file),
            );
            $this->assertSame(0, $this->lint($this->workDir . '/out/' . $file));
        }
    }

    #[Test]
    #[DataProvider('provideRejects_invalid_request_prefix_before_writing_filesCases')]
    public function rejects_invalid_request_prefix_before_writing_files(string $prefix): void
    {
        $this->assertSame(StubsCommand::EXIT_USAGE, $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(), '--adapter=laravel', '--request-prefix=' . $prefix,
            '--output-dir=' . $this->workDir . '/out',
        ])));
        $this->assertStringContainsString('--request-prefix', $this->stderr);
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    #[Test]
    public function phpunit_response_only_stubs_reject_a_request_prefix(): void
    {
        $this->assertSame(StubsCommand::EXIT_USAGE, $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $this->writeSpec(), '--request-prefix=/api', '--output-dir=' . $this->workDir . '/out',
        ])));
        $this->assertStringContainsString('phpunit', $this->stderr);
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');
    }

    #[DataProvider('provideA_method_key_that_would_leave_the_output_directory_is_refusedCases')]
    #[Test]
    public function a_method_key_that_would_leave_the_output_directory_is_refused(string $method): void
    {
        $operation = ['responses' => ['200' => ['description' => 'ok']]];
        $spec = $this->writeInlineSpec('escape', ['/things' => ['additionalOperations' => [
            'VERSION-CONTROL' => $operation,
            $method => $operation,
        ]]]);
        $argv = ['--spec=' . $spec, '--adapter=pest', '--output-dir=' . $this->workDir . '/out'];

        $this->assertSame(StubsCommand::EXIT_USAGE, $this->command()->run(StubsCommand::parseArgv([...$argv, '--dry-run'])));
        $this->assertStringNotContainsString('Would write', $this->stdout);
        $this->assertDirectoryDoesNotExist($this->workDir . '/out');

        $this->stderr = '';
        $this->assertSame(StubsCommand::EXIT_USAGE, $this->command()->run(StubsCommand::parseArgv($argv)));
        $this->assertStringContainsString('/things', $this->stderr);
        $this->assertDirectoryDoesNotExist($this->workDir . '/escaped');
        // A name that stays inside --output keeps the file name it always had.
        $this->assertSame(['Version-controlThingsTest.php'], $this->generatedFiles());
    }

    #[Test]
    public function an_urlencoded_response_is_validated_but_a_multipart_one_is_not(): void
    {
        // Issue #488: an urlencoded response schema is enforced field by
        // field, so its stub carries no skip note; multipart still does.
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]];
        $spec = $this->writeInlineSpec('formresponses', [
            '/form' => ['get' => ['responses' => ['200' => ['content' => [
                'application/x-www-form-urlencoded' => ['schema' => $schema],
            ]]]]],
            '/multipart' => ['get' => ['responses' => ['200' => ['content' => [
                'multipart/form-data' => ['schema' => $schema],
            ]]]]],
        ]);

        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--adapter=laravel',
            '--output-dir=' . $this->workDir . '/out',
        ]));

        $this->assertStringNotContainsString(
            'can only validate as Skipped',
            $this->unwrapComments((string) file_get_contents($this->workDir . '/out/GetFormTest.php')),
        );
        $this->assertStringContainsString(
            'this response can only validate as Skipped',
            $this->unwrapComments((string) file_get_contents($this->workDir . '/out/GetMultipartTest.php')),
        );
    }

    private function command(): StubsCommand
    {
        return new StubsCommand(
            function (string $message): void {
                $this->stdout .= $message;
            },
            function (string $message): void {
                $this->stderr .= $message;
            },
            'gesso stubs',
        );
    }

    /**
     * @param array<string, mixed> $paths
     */
    private function writeInlineSpec(string $name, array $paths): string
    {
        $path = $this->workDir . '/' . $name . '.json';
        file_put_contents($path, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => $name, 'version' => '1.0.0'],
            'paths' => $paths,
        ], JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * Regenerate into a second directory to confirm names are stable.
     *
     * @return list<string>
     */
    private function rerunClassNamesFor(string $spec): array
    {
        $this->command()->run(StubsCommand::parseArgv([
            '--spec=' . $spec,
            '--output-dir=' . $this->workDir . '/rerun',
        ]));

        $files = [];
        foreach (scandir($this->workDir . '/rerun') ?: [] as $entry) {
            if (str_contains($entry, '.php')) {
                $files[] = $entry;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Execute the emitted test, not a reimplementation of its literals. Only
     * the adapters that need no application (phpunit, symfony) can run here.
     */
    private function assertGeneratedTestPasses(string $file): void
    {
        file_put_contents($file, preg_replace('/^.*\$this->markTestIncomplete\(.*\);\R/m', '', (string) file_get_contents($file)));
        $bootstrap = $this->workDir . '/bootstrap.php';
        file_put_contents($bootstrap, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true)
            . '; \\Studio\\Gesso\\Spec\\OpenApiSpecLoader::configure(' . var_export($this->workDir, true) . ');');
        $lines = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/vendor/bin/phpunit')
            . ' --no-configuration --no-progress --bootstrap ' . escapeshellarg($bootstrap)
            . ' ' . escapeshellarg($file) . ' 2>&1', $lines, $status);
        $this->assertSame(0, $status, implode("\n", $lines));
    }

    private function lint(string $file): int
    {
        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $status);

        return $status;
    }

    /** A two-operation spec: one GET and one POST, each with a single response. */
    private function writeSpec(): string
    {
        $path = $this->workDir . '/petstore.json';
        file_put_contents($path, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Pets', 'version' => '1.0.0'],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'operationId' => 'listPets',
                        'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['type' => 'array']]]]],
                    ],
                    'post' => [
                        'operationId' => 'createPet',
                        'requestBody' => ['content' => ['application/json' => [
                            'schema' => ['type' => 'object'],
                            'example' => ['name' => 'Fido'],
                        ]]],
                        'responses' => ['201' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        return $path;
    }

    /** @param array<string, list<array{string, string, string}>> $endpoints */
    private function writeCoverage(array $endpoints, string $specName = 'petstore'): string
    {
        $rows = [];
        foreach ($endpoints as $endpoint => $responses) {
            [$method, $path] = explode(' ', $endpoint, 2);
            $rows[] = [
                'method' => $method,
                'path' => $path,
                'responses' => array_map(static fn(array $row): array => [
                    'status_key' => $row[0],
                    'content_type_key' => $row[1],
                    'response_state' => $row[2],
                ], $responses),
            ];
        }

        $path = $this->workDir . '/coverage.json';
        file_put_contents($path, json_encode([
            'schema_version' => 3,
            'specs' => [$specName => ['endpoints' => $rows]],
        ], JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * Join the continuation lines of a wrapped `//` comment, so an assertion
     * can name the whole sentence without pinning where wordwrap() broke it.
     */
    private function unwrapComments(string $code): string
    {
        return (string) preg_replace('/\n\s*\/\/ /', ' ', $code);
    }

    /** @return list<string> */
    private function generatedFiles(string $subdirectory = 'out'): array
    {
        $directory = $this->workDir . '/' . $subdirectory;
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if (str_contains($entry, '.php')) {
                $files[] = $entry;
            }
        }
        sort($files);

        return $files;
    }
}
