<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const E_USER_WARNING;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_INT_MAX;
use const SORT_REGULAR;

use GuzzleHttp\Psr7\HttpFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiPathMatcher;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Studio\Gesso\Tests\Helpers\FakeHttpClient;
use Studio\Gesso\Validation\Request\RequestBodyValidator;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;
use Studio\Gesso\ValidationIssue;

use function array_column;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function chdir;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fsockopen;
use function getcwd;
use function glob;
use function in_array;
use function json_decode;
use function json_encode;
use function md5;
use function mkdir;
use function preg_replace;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function realpath;
use function restore_error_handler;
use function rmdir;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function stream_socket_get_name;
use function stream_socket_server;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;
use function usleep;

class DoctorCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/openapi-doctor-' . uniqid('', true);
        mkdir($this->workDir);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        foreach (glob($this->workDir . '/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->workDir);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, float, mixed, mixed}> */
    public static function provideDecimal_counts_agree_in_doctor_requests_and_responsesCases(): iterable
    {
        // The six decimal groups in the pinned Draft 07 and 2020-12 suites.
        foreach (['3.0.3', '3.1.0', '3.2.1'] as $version) {
            yield $version . ' minLength' => [$version, 'minLength', 2.0, 'foo', 'f'];
            yield $version . ' maxLength' => [$version, 'maxLength', 2.0, 'f', 'foo'];
            yield $version . ' minItems' => [$version, 'minItems', 1.0, [1, 2], []];
            yield $version . ' maxItems' => [$version, 'maxItems', 2.0, [1], [1, 2, 3]];
            yield $version . ' minProperties' => [$version, 'minProperties', 1.0, (object) ['foo' => 1, 'bar' => 2], (object) []];
            yield $version . ' maxProperties' => [$version, 'maxProperties', 2.0, (object) ['foo' => 1], (object) ['foo' => 1, 'bar' => 2, 'baz' => 3]];
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideA_schema_opis_cannot_parse_is_a_structure_error_in_doctor_and_runtimeCases(): iterable
    {
        yield '3.1 boolean exclusiveMinimum' => ['3.1.0', ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true]];
        yield '3.2 nested boolean exclusiveMaximum' => ['3.2.0', ['type' => 'object', 'properties' => ['n' => ['type' => 'integer', 'exclusiveMaximum' => true]]]];
        yield '3.1 $data in minimum' => ['3.1.0', ['type' => 'integer', 'minimum' => ['$data' => '/p']]];
        yield '3.0 string minimum' => ['3.0.3', ['type' => 'integer', 'minimum' => 'x']];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, mixed}>
     */
    public static function provideA_subschema_opis_never_reads_is_clean_in_doctor_and_runtimeCases(): iterable
    {
        $bogus = ['type' => 'bogus'];

        yield '3.1 then without if' => ['3.1.0', ['type' => 'object', 'then' => $bogus], ['a' => 1]];
        yield '3.1 else without if' => ['3.1.0', ['type' => 'object', 'else' => $bogus], ['a' => 1]];
        yield '3.0 prefixItems' => ['3.0.3', ['type' => 'array', 'prefixItems' => [$bogus]], ['a']];
        yield '3.1 additionalItems' => ['3.1.0', ['type' => 'array', 'additionalItems' => $bogus], [1]];
        yield '3.0 additionalItems without array items' => ['3.0.3', ['type' => 'array', 'items' => ['type' => 'integer'], 'additionalItems' => $bogus], [1]];
        yield '3.0 dependentSchemas' => ['3.0.3', ['type' => 'object', 'dependentSchemas' => ['a' => $bogus]], ['a' => 1]];
        yield '3.0 unevaluatedProperties' => ['3.0.3', ['type' => 'object', 'unevaluatedProperties' => $bogus], ['a' => 1]];
        yield '3.1 contentSchema' => ['3.1.0', ['type' => 'string', 'contentMediaType' => 'application/json', 'contentSchema' => $bogus], 's'];

        // Issue #980: an encoding opis cannot decode is an annotation under Draft 06/07 too.
        $base32 = ['type' => 'object', 'properties' => ['blob' => ['type' => 'string', 'contentEncoding' => 'base32']]];
        $base32Json = ['type' => 'string', 'contentEncoding' => 'base32', 'contentMediaType' => 'application/json'];
        yield '3.0 unknown contentEncoding' => ['3.0.3', $base32, ['blob' => 'MZXW6===']];
        yield '3.0 unknown contentEncoding with contentMediaType' => ['3.0.3', $base32Json, 'PMRGCIR2GF6Q===='];
        yield '3.1 unknown contentEncoding' => ['3.1.0', $base32, ['blob' => 'MZXW6===']];
        yield '3.1 Draft 07 unknown contentEncoding' => ['3.1.0', ['$schema' => 'http://json-schema.org/draft-07/schema#'] + $base32, ['blob' => 'MZXW6===']];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideA_schema_opis_rejects_while_loading_is_a_structure_error_in_doctor_and_runtimeCases(): iterable
    {
        $twice = '{"type":"object","properties":{"a":{"$ref":"#/components/schemas/Meta"},"b":{"$ref":"#/components/schemas/Meta"}}}';
        $meta = '{"Meta":{"type":"object","default":{"$id":"https://example.com/meta"}}}';
        $infinite = '{"type":"object","properties":{"price":{"type":"number","maximum":1e999}}}';

        foreach (['3.0.3', '3.1.0'] as $openapi) {
            yield "{$openapi} \$id in a default reached twice" => [$openapi, $twice, $meta];
            yield "{$openapi} infinite maximum" => [$openapi, $infinite, '{}'];
        }
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function provideOpenapi_32_dialects_apply_to_requests_and_responsesCases(): iterable
    {
        yield 'implicit' => [null, null];
        foreach (['2025-09-17', '2026-02-26'] as $date) {
            $uri = 'https://spec.openapis.org/oas/3.2/dialect/' . $date;
            yield 'document ' . $date => [$uri, null];
            yield 'schema ' . $date => ['http://json-schema.org/draft-07/schema#', $uri];
        }
    }

    #[Test]
    public function parses_repeatable_specs_and_prefixes(): void
    {
        $this->assertSame(
            [
                'specs' => ['front.json', 'admin.yaml'],
                'strip_prefixes' => ['/api', '/internal'],
                'remote_ref_hosts' => ['specs.example.com', 'schemas.example.com'],
                'acknowledged_unvalidatable_schemes' => ['ClientBasicAuth', 'LegacyOAuth', 'mTLS'],
                'invalid_options' => [],
                'format' => 'json',
                'output_file' => 'build/doctor.json',
                'allow_remote_refs' => true,
                'remote_ref_max_bytes' => '4096',
                'local_ref_root' => '/trusted/openapi',
                'phpunit_snippet' => true,
                'emit_config' => true,
            ],
            DoctorCommand::parseArgv([
                '--spec=front.json,admin.yaml',
                '--strip-prefix=/api',
                '--strip-prefix=/internal',
                '--format=json',
                '--output-file=build/doctor.json',
                '--allow-remote-refs',
                '--remote-ref-host=specs.example.com',
                '--remote-ref-host=schemas.example.com',
                '--remote-ref-max-bytes=4096',
                '--local-ref-root=/trusted/openapi',
                '--acknowledge-unvalidatable-scheme=ClientBasicAuth,LegacyOAuth',
                '--acknowledge-unvalidatable-scheme=mTLS',
                '--phpunit-snippet',
                '--emit-config',
            ]),
        );
    }

    #[Test]
    public function local_ref_root_allows_shared_files_inside_an_explicit_common_boundary(): void
    {
        $specDir = $this->workDir . '/specs';
        $sharedDir = $this->workDir . '/shared';
        mkdir($specDir);
        mkdir($sharedDir);
        $root = $specDir . '/root.json';
        file_put_contents($root, (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => ['Shared' => ['$ref' => '../shared/schema.json']]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($sharedDir . '/schema.json', '{"type":"string"}');

        try {
            $output = '';
            $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
                $output .= $message;
            });
            $exit = $command->run(['specs' => [$root], 'format' => 'json']);
            $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
            $this->assertStringContainsString('--local-ref-root', $report['issues'][0]['suggestion']);

            $output = '';
            $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
                $output .= $message;
            });
            $exit = $command->run([
                'specs' => [$root],
                'format' => 'json',
                'local_ref_root' => $this->workDir,
                'phpunit_snippet' => true,
            ]);
            $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame(DoctorCommand::EXIT_OK, $exit);
            $this->assertStringContainsString('specs/root', $report['phpunit']);
        } finally {
            unlink($root);
            unlink($sharedDir . '/schema.json');
            rmdir($specDir);
            rmdir($sharedDir);
        }
    }

    #[Test]
    public function reports_versioned_json_counts_for_multiple_specs(): void
    {
        $first = $this->writeSpec('front.json', $this->validSpec('/pets'));
        $second = $this->writeSpec('admin.json', $this->validSpec('/users'));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run([
            'specs' => [$first, $second],
            'strip_prefixes' => ['/api'],
            'format' => 'json',
            'phpunit_snippet' => true,
        ]);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(DoctorCommand::JSON_SCHEMA_VERSION, $report['schema_version']);
        $this->assertSame('ok', $report['status']);
        $this->assertSame(2, $report['summary']['specs']);
        $this->assertSame(2, $report['summary']['operations']);
        $this->assertSame(2, $report['summary']['responses']);
        $this->assertStringContainsString("'names' => ['front', 'admin']", $report['phpunit']);
        $this->assertStringContainsString("'strip_prefixes' => ['/api']", $report['phpunit']);
        // The flat v2 parameters are deprecated, so the snippet sets none.
        $this->assertStringNotContainsString('<parameter', $report['phpunit']);
    }

    #[Test]
    public function malformed_and_unresolved_specs_exit_non_zero_with_stable_categories(): void
    {
        $malformed = $this->writeSpec('malformed.json', '{nope');
        $unresolved = $this->writeSpec('unresolved.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => ['Missing' => ['$ref' => './missing.json']]],
        ], JSON_THROW_ON_ERROR));

        foreach ([[$malformed, 'parser'], [$unresolved, 'references']] as [$path, $category]) {
            $output = '';
            $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
                $output .= $message;
            });
            $exit = $command->run(['specs' => [$path], 'format' => 'json']);
            $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
            $this->assertSame('error', $report['status']);
            $this->assertSame($category, $report['issues'][0]['category']);
        }
    }

    #[Test]
    public function issues_carry_the_failure_code_of_their_category(): void
    {
        $malformed = $this->writeSpec('malformed.json', '{nope');

        $json = '';
        (new DoctorCommand(stdoutWriter: static function (string $message) use (&$json): void {
            $json .= $message;
        }))->run(['specs' => [$malformed], 'format' => 'json']);
        $issue = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['issues'][0];

        $this->assertSame('GSO302', $issue['code']);
        $this->assertSame('https://studio-design.github.io/gesso/3.x/failure-codes#gso302', $issue['docs_url']);

        $text = '';
        (new DoctorCommand(stdoutWriter: static function (string $message) use (&$text): void {
            $text .= $message;
        }))->run(['specs' => [$malformed]]);

        $this->assertStringContainsString('ERROR [GSO302] [parser]', $text);
    }

    #[Test]
    public function resolves_http_refs_with_injected_psr_transport(): void
    {
        $url = 'https://example.com/pet.json';
        $root = $this->writeSpec('remote.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => ['$ref' => $url]]],
            ]]]]],
        ], JSON_THROW_ON_ERROR));
        $client = new FakeHttpClient([$url => FakeHttpClient::jsonResponse('{"type":"object"}')]);
        $output = '';
        $command = new DoctorCommand(
            stdoutWriter: static function (string $message) use (&$output): void {
                $output .= $message;
            },
            remoteTransportFactory: static fn(): array => [$client, new HttpFactory()],
        );

        $exit = $command->run([
            'specs' => [$root],
            'format' => 'json',
            'allow_remote_refs' => true,
            'remote_ref_hosts' => ['example.com'],
        ]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame('ok', $report['status']);
        $this->assertSame([$url], $client->sentUrls());
    }

    #[Test]
    public function auto_wired_symfony_client_returns_redirects_instead_of_following_them(): void
    {
        // Guzzle is present in the dev tree, so remoteTransport() never picks
        // the Symfony branch here; drive the client it wraps directly. A real
        // loopback server is required because MockHttpClient never follows
        // redirects.
        $router = $this->workDir . '/router.php';
        file_put_contents($router, <<<'PHP'
            <?php
            if ($_SERVER['REQUEST_URI'] === '/redirect.json') {
                header('Location: /target.json', true, 302);

                return;
            }
            header('Content-Type: application/json');
            echo '{"type":"object"}';
            PHP);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $base = 'http://' . $address;
        $process = proc_open([PHP_BINARY, '-S', $address, $router], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertNotFalse($process);

        try {
            $probe = false;
            for ($attempt = 0; $attempt < 100 && $probe === false; $attempt++) {
                usleep(50_000);
                $probe = @fsockopen('tcp://' . $address);
            }
            $this->assertNotFalse($probe, 'php -S did not start');
            fclose($probe);

            $client = (new ReflectionMethod(DoctorCommand::class, 'symfonyHttpClientWithoutRedirects'))->invoke(null);

            $redirect = $client->request('GET', $base . '/redirect.json');
            $this->assertSame(302, $redirect->getStatusCode());
            $this->assertSame(['/target.json'], $redirect->getHeaders(false)['location'] ?? null);

            $direct = $client->request('GET', $base . '/target.json');
            $this->assertSame(200, $direct->getStatusCode());
            $this->assertSame('{"type":"object"}', $direct->getContent());
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    #[Test]
    public function a_stray_positional_token_is_a_usage_error(): void
    {
        $options = DoctorCommand::parseArgv(['doctor', '--spec=x.json']);
        $this->assertSame(['doctor'], $options['invalid_options']);

        $stderr = '';
        $command = new DoctorCommand(stderrWriter: static function (string $message) use (&$stderr): void {
            $stderr .= $message;
        });

        $this->assertSame(DoctorCommand::EXIT_USAGE, $command->run($options));
        $this->assertStringStartsWith('[OpenAPI Doctor] Unknown argument(s): doctor', $stderr);
    }

    #[Test]
    public function usage_errors_keep_their_precedence(): void
    {
        $stderr = '';
        $command = new DoctorCommand(stderrWriter: static function (string $message) use (&$stderr): void {
            $stderr .= $message;
        });

        $this->assertSame(DoctorCommand::EXIT_USAGE, $command->run(['invalid_options' => ['--nope'], 'format' => 'yaml']));
        $this->assertStringStartsWith('[OpenAPI Doctor] Unknown argument(s): --nope', $stderr);

        $stderr = '';
        $this->assertSame(DoctorCommand::EXIT_USAGE, $command->run(['format' => 'yaml']));
        $this->assertStringStartsWith('[OpenAPI Doctor] At least one --spec is required.', $stderr);
    }

    #[Test]
    public function remote_refs_require_an_explicit_host_allowlist(): void
    {
        $spec = $this->writeSpec('root.json', $this->validSpec('/pets'));
        $stderr = '';
        $command = new DoctorCommand(stderrWriter: static function (string $message) use (&$stderr): void {
            $stderr .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'allow_remote_refs' => true,
        ]);

        $this->assertSame(DoctorCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('--remote-ref-host', $stderr);
    }

    #[Test]
    public function remote_ref_max_bytes_requires_remote_refs(): void
    {
        $spec = $this->writeSpec('root.json', $this->validSpec('/pets'));
        $stderr = '';
        $command = new DoctorCommand(stderrWriter: static function (string $message) use (&$stderr): void {
            $stderr .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'remote_ref_max_bytes' => '1024',
        ]);

        $this->assertSame(DoctorCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('--remote-ref-max-bytes requires --allow-remote-refs', $stderr);
    }

    #[Test]
    public function remote_ref_max_bytes_must_be_a_positive_integer(): void
    {
        $spec = $this->writeSpec('root.json', $this->validSpec('/pets'));
        $stderr = '';
        $command = new DoctorCommand(stderrWriter: static function (string $message) use (&$stderr): void {
            $stderr .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'allow_remote_refs' => true,
            'remote_ref_hosts' => ['example.com'],
            'remote_ref_max_bytes' => '0',
        ]);

        $this->assertSame(DoctorCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('positive integer', $stderr);
    }

    #[Test]
    public function fails_when_runtime_extension_priority_would_shadow_requested_spec(): void
    {
        $this->writeSpec('root.json', $this->validSpec('/json'));
        $yaml = $this->writeSpec('root.yaml', "openapi: 3.1.0\ninfo: {title: Test, version: '1'}\npaths: {}\n");
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run(['specs' => [$yaml], 'format' => 'json']);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame('configuration', $report['issues'][0]['category']);
        $this->assertStringContainsString('selects', $report['issues'][0]['message']);
    }

    #[Test]
    public function separates_warning_and_skipped_feature_diagnostics(): void
    {
        $spec = $this->writeSpec('features.json', (string) json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'unevaluatedProperties' => false,
                ]]],
            ]]]]],
            'components' => ['securitySchemes' => ['oauth' => ['type' => 'oauth2']]],
        ], JSON_THROW_ON_ERROR));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run(['specs' => [$spec], 'format' => 'json']);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame('warning', $report['status']);
        $this->assertSame(1, $report['summary']['warnings']);
        $this->assertSame(1, $report['summary']['skipped']);
        $this->assertSame(['skipped', 'warning'], array_column($report['issues'], 'severity'));
    }

    #[Test]
    public function acknowledged_unvalidatable_scheme_is_marked_in_skipped_feature_output(): void
    {
        // Issue #445: the doctor reflects a scheme-scoped acknowledgement —
        // the scheme is still listed as a skipped feature, but marked as
        // acknowledged instead of prompting for a separate auth test.
        $spec = $this->writeSpec('acknowledged.json', (string) json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]],
            'components' => ['securitySchemes' => [
                'ClientBasicAuth' => ['type' => 'http', 'scheme' => 'basic'],
                'oauth' => ['type' => 'oauth2'],
            ]],
        ], JSON_THROW_ON_ERROR));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'format' => 'json',
            'acknowledged_unvalidatable_schemes' => ['ClientBasicAuth'],
        ]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame(['skipped', 'skipped'], array_column($report['issues'], 'severity'));

        $acknowledged = $report['issues'][0];
        $this->assertStringContainsString('ClientBasicAuth', $acknowledged['message']);
        $this->assertStringContainsString('acknowledged', $acknowledged['message']);
        $this->assertNull($acknowledged['suggestion']);

        $unacknowledged = $report['issues'][1];
        $this->assertStringContainsString('oauth', $unacknowledged['message']);
        $this->assertStringNotContainsString('acknowledged', $unacknowledged['message']);
        $this->assertNotNull($unacknowledged['suggestion']);
    }

    #[Test]
    public function acknowledging_a_scheme_missing_from_the_spec_is_a_configuration_warning(): void
    {
        $spec = $this->writeSpec('ack-missing.json', $this->validSpec('/pets'));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'format' => 'json',
            'acknowledged_unvalidatable_schemes' => ['Ghost'],
        ]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame('warning', $report['status']);
        $this->assertSame('warning', $report['issues'][0]['severity']);
        $this->assertSame('configuration', $report['issues'][0]['category']);
        $this->assertStringContainsString('Ghost', $report['issues'][0]['message']);
        $this->assertStringContainsString('not defined in components.securitySchemes', $report['issues'][0]['message']);
    }

    #[Test]
    public function acknowledging_a_validatable_scheme_is_a_configuration_warning(): void
    {
        $spec = $this->writeSpec('ack-validatable.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]],
            'components' => ['securitySchemes' => [
                'BearerAuth' => ['type' => 'http', 'scheme' => 'bearer'],
            ]],
        ], JSON_THROW_ON_ERROR));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'format' => 'json',
            'acknowledged_unvalidatable_schemes' => ['BearerAuth'],
        ]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame('warning', $report['issues'][0]['severity']);
        $this->assertSame('configuration', $report['issues'][0]['category']);
        $this->assertStringContainsString('BearerAuth', $report['issues'][0]['message']);
        $this->assertStringContainsString('can enforce', $report['issues'][0]['message']);
    }

    #[Test]
    public function http_bearer_with_uppercase_scheme_is_not_reported_as_skipped(): void
    {
        // RFC 7235 §2.1: HTTP auth scheme names are case-insensitive, and the
        // runtime classifies `scheme: Bearer` as enforceable bearer auth. The
        // doctor must use the same classification — a case-sensitive compare
        // would report an enforced scheme as a skipped feature.
        $spec = $this->writeSpec('caps-bearer.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]],
            'components' => ['securitySchemes' => [
                'CapsBearer' => ['type' => 'http', 'scheme' => 'Bearer'],
            ]],
        ], JSON_THROW_ON_ERROR));

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame('ok', $report['status']);
        $this->assertSame([], $report['issues']);
    }

    #[Test]
    public function reserved_header_parameters_are_ignored_by_doctor_and_runtime_alike(): void
    {
        // OAS 3.0/3.1/3.2: an in:header `Accept` / `Content-Type` /
        // `Authorization` parameter definition "SHALL be ignored" — even one
        // with a malformed schema. The doctor must not call such a spec
        // compatible while the runtime fails every request to the operation.
        $spec = $this->writeSpec('reserved-headers.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => [
                'parameters' => [
                    ['name' => 'authorization', 'in' => 'header', 'required' => true, 'schema' => 'not-a-schema'],
                    ['name' => 'ACCEPT', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'integer']],
                ],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
        ], JSON_THROW_ON_ERROR));

        try {
            $report = $this->runJsonDoctor($spec, $exit);
            OpenApiSpecLoader::configure($this->workDir);
            $result = (new OpenApiRequestValidator())->validate('reserved-headers', 'GET', '/pets', [], [], DecodedBody::absent(), null);
        } finally {
            OpenApiSpecLoader::reset();
        }

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);
        $this->assertTrue($result->isValid(), $result->errorMessage());
    }

    #[Test]
    public function acknowledging_an_uppercase_bearer_scheme_warns_without_contradicting_skipped_output(): void
    {
        // The acknowledged rot check already classifies via the runtime rules,
        // so an acknowledged `scheme: Bearer` must produce exactly one signal:
        // the "can enforce" configuration warning — not an additional
        // "not enforced — acknowledged" skipped entry for the same scheme.
        $spec = $this->writeSpec('ack-caps-bearer.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]],
            'components' => ['securitySchemes' => [
                'CapsBearer' => ['type' => 'http', 'scheme' => 'Bearer'],
            ]],
        ], JSON_THROW_ON_ERROR));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'format' => 'json',
            'acknowledged_unvalidatable_schemes' => ['CapsBearer'],
        ]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertCount(1, $report['issues']);
        $this->assertSame('warning', $report['issues'][0]['severity']);
        $this->assertSame('configuration', $report['issues'][0]['category']);
        $this->assertStringContainsString('can enforce', $report['issues'][0]['message']);
    }

    #[Test]
    public function malformed_security_schemes_are_reported_as_errors(): void
    {
        // Runtime validation hard-errors on a request secured by a malformed
        // scheme; the doctor must not report the same spec as fully
        // compatible. Covers both a missing required field (`type: http`
        // without `scheme`) and a non-string `type`.
        $spec = $this->writeSpec('malformed-schemes.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => [
                'security' => [['Broken' => []]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['securitySchemes' => [
                'Broken' => ['type' => 'http'],
                'NoType' => ['type' => 123],
            ]],
        ], JSON_THROW_ON_ERROR));

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame('error', $report['status']);
        $this->assertSame(['error', 'error'], array_column($report['issues'], 'severity'));
        $this->assertSame(['structure', 'structure'], array_column($report['issues'], 'category'));
        $this->assertStringContainsString('`Broken` is malformed', $report['issues'][0]['message']);
        $this->assertStringContainsString("'scheme' field", $report['issues'][0]['message']);
        $this->assertStringContainsString('`NoType` is malformed', $report['issues'][1]['message']);
        $this->assertStringContainsString("'type' field", $report['issues'][1]['message']);
    }

    #[Test]
    public function non_object_security_schemes_container_is_a_structure_error(): void
    {
        // Runtime validation hard-errors when `components.securitySchemes`
        // decodes to a non-object and any security requirement exists; the
        // doctor must not report such a spec as fully compatible. An absent
        // key stays silent — only a present-but-wrong node is a defect.
        foreach ([[null, 'null'], ['invalid', 'string']] as [$container, $expectedType]) {
            $spec = $this->writeSpec("container-{$expectedType}.json", (string) json_encode([
                'openapi' => '3.1.0',
                'info' => ['title' => 'Test', 'version' => '1'],
                'paths' => ['/pets' => ['get' => [
                    'security' => [['Broken' => []]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]]],
                'components' => ['securitySchemes' => $container],
            ], JSON_THROW_ON_ERROR));

            $report = $this->runJsonDoctor($spec, $exit);

            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, $expectedType);
            $this->assertSame(['error'], array_column($report['issues'], 'severity'), $expectedType);
            $this->assertSame('structure', $report['issues'][0]['category'], $expectedType);
            $this->assertStringContainsString('components.securitySchemes must be an object', $report['issues'][0]['message'], $expectedType);
            $this->assertStringContainsString("got {$expectedType}", $report['issues'][0]['message'], $expectedType);
        }
    }

    #[Test]
    public function non_object_components_node_is_a_structure_error(): void
    {
        // `components: null` / `components: invalid` leaves every referenced
        // scheme unresolvable — runtime hard-errors with "undefined scheme"
        // as soon as a security requirement exists. A present-but-non-object
        // node must not be conflated with an absent `components` key.
        foreach ([[null, 'null'], ['invalid', 'string']] as [$components, $expectedType]) {
            $spec = $this->writeSpec("components-{$expectedType}.json", (string) json_encode([
                'openapi' => '3.1.0',
                'info' => ['title' => 'Test', 'version' => '1'],
                'paths' => ['/pets' => ['get' => [
                    'security' => [['Broken' => []]],
                    'responses' => ['200' => ['description' => 'ok']],
                ]]],
                'components' => $components,
            ], JSON_THROW_ON_ERROR));

            $report = $this->runJsonDoctor($spec, $exit);

            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, $expectedType);
            $this->assertSame(['error'], array_column($report['issues'], 'severity'), $expectedType);
            $this->assertSame('structure', $report['issues'][0]['category'], $expectedType);
            $this->assertStringContainsString('`components` must be an object', $report['issues'][0]['message'], $expectedType);
            $this->assertStringContainsString("got {$expectedType}", $report['issues'][0]['message'], $expectedType);
        }
    }

    #[Test]
    public function non_object_security_scheme_definition_is_a_structure_error(): void
    {
        // `Broken: null` / `Str: "invalid"` are resolved as "undefined
        // scheme" hard errors at runtime when referenced; the doctor reports
        // them as structure errors at the definition site.
        $spec = $this->writeSpec('non-object-defs.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => [
                'security' => [['Broken' => []]],
                'responses' => ['200' => ['description' => 'ok']],
            ]]],
            'components' => ['securitySchemes' => [
                'Broken' => null,
                'Str' => 'invalid',
            ]],
        ], JSON_THROW_ON_ERROR));

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame(['error', 'error'], array_column($report['issues'], 'severity'));
        $this->assertSame(['structure', 'structure'], array_column($report['issues'], 'category'));
        $this->assertStringContainsString('`Broken` must be an object, got null', $report['issues'][0]['message']);
        $this->assertStringContainsString('`Str` must be an object, got string', $report['issues'][1]['message']);
    }

    #[Test]
    public function acknowledging_a_malformed_scheme_does_not_mask_the_error(): void
    {
        // The runtime ignores acknowledgements for malformed definitions (the
        // hard error is the signal); the doctor must do the same instead of
        // marking the scheme as an acknowledged skipped feature.
        $spec = $this->writeSpec('ack-malformed.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]],
            'components' => ['securitySchemes' => [
                'Broken' => ['type' => 'http'],
            ]],
        ], JSON_THROW_ON_ERROR));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'format' => 'json',
            'acknowledged_unvalidatable_schemes' => ['Broken'],
        ]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame(['error'], array_column($report['issues'], 'severity'));
        $this->assertStringContainsString('`Broken` is malformed', $report['issues'][0]['message']);
    }

    #[Test]
    public function phpunit_snippet_includes_acknowledged_schemes(): void
    {
        // The "Equivalent PHPUnit configuration" must reproduce the doctor
        // invocation: dropping the acknowledgement from the snippet would
        // silently re-enable the warnings the user just scoped out. The `&`
        // pins that the gesso.php half is PHP source, not XML-escaped.
        $spec = $this->writeSpec('snippet.json', $this->validSpec('/pets'));
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });

        $exit = $command->run([
            'specs' => [$spec],
            'format' => 'json',
            'phpunit_snippet' => true,
            'acknowledged_unvalidatable_schemes' => ['ClientBasicAuth', 'A&B'],
        ]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertStringContainsString(
            "'acknowledged_unvalidatable_schemes' => ['ClientBasicAuth', 'A&B']",
            $report['phpunit'],
        );
    }

    #[Test]
    public function rejects_malformed_response_objects_instead_of_counting_them(): void
    {
        $spec = $this->writeSpec('response-null.json', $this->specWithResponse(null));
        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame('error', $report['status']);
        $this->assertSame(0, $report['summary']['responses']);
        $this->assertSame('structure', $report['issues'][0]['category']);
        $this->assertStringContainsString('responses[200]', $report['issues'][0]['message']);
        $this->assertStringContainsString('got null', $report['issues'][0]['message']);
    }

    #[Test]
    public function ignores_specification_extensions_on_a_responses_object(): void
    {
        // Issue #493: `x-` keys are legal on a Responses Object and are skipped
        // at runtime; doctor must neither count nor structurally reject them.
        $spec = $this->writeSpec('response-extensions.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => [
                '200' => ['description' => 'ok'],
                'x-doc' => ['owner' => 'platform-team'],
                'x-owner' => 'platform-team',
            ]]]],
        ], JSON_THROW_ON_ERROR));
        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame(1, $report['summary']['responses']);
    }

    #[Test]
    public function rejects_nested_response_nodes_using_runtime_malformed_node_rules(): void
    {
        $cases = [
            ['content' => null],
            ['content' => ['application/json' => null]],
            ['content' => ['application/json' => ['schema' => null]]],
            ['content' => ['application/json' => ['schema' => [['type' => 'string']]]]],
            ['content' => ['application/json' => ['itemSchema' => 'string']]],
        ];

        foreach ($cases as $index => $response) {
            $spec = $this->writeSpec("response-malformed-{$index}.json", $this->specWithResponse($response));
            $report = $this->runJsonDoctor($spec, $exit);

            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, "case {$index}");
            $this->assertSame(0, $report['summary']['responses'], "case {$index}");
            $this->assertSame('structure', $report['issues'][0]['category'], "case {$index}");
        }
    }

    #[Test]
    public function rejects_malformed_discriminator_in_response_schema_with_default_enforcement(): void
    {
        $spec = $this->writeSpec('response-discriminator.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'discriminator' => ['propertyName' => 'type', 'mapping' => 'not-an-object'],
                ]]],
            ]]]]],
        ], JSON_THROW_ON_ERROR));
        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame('error', $report['status']);
        $this->assertSame('structure', $report['issues'][0]['category']);
        $this->assertStringContainsString('discriminator.mapping', $report['issues'][0]['message']);
    }

    #[Test]
    public function rejects_malformed_discriminator_in_component_schema_with_default_enforcement(): void
    {
        $spec = $this->writeSpec('component-discriminator.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => ['Pet' => [
                'type' => 'object',
                'discriminator' => ['propertyName' => 'type', 'mapping' => 'not-an-object'],
            ]]],
        ], JSON_THROW_ON_ERROR));
        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame('error', $report['status']);
        $this->assertSame('structure', $report['issues'][0]['category']);
        $this->assertStringContainsString('discriminator.mapping', $report['issues'][0]['message']);
    }

    #[Test]
    public function omitted_paths_and_responses_are_legal_from_openapi_31_on(): void
    {
        // `paths` and an operation's `responses` lost their REQUIRED marker in
        // OAS 3.1 (https://spec.openapis.org/oas/v3.1.1#openapi-object,
        // #operation-object). Both official example documents below come from
        // OAI/learn.openapis.org and previously failed the doctor outright.
        $cases = [
            // webhook-example: describes only `webhooks`, no `paths` at all.
            // The webhook is inspected and counted like any operation.
            ['3.1.0', ['webhooks' => ['newPet' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]]]], 1, 1],
            // non-oauth-scopes: an operation carrying only `security`.
            ['3.1.0', ['paths' => ['/users' => ['get' => ['security' => [['bearerAuth' => ['read:users']]]]]]], 1, 0],
            // 3.2-tags-example: operations carrying only `tags` / `summary`.
            ['3.2.0', ['paths' => ['/flights' => ['get' => ['tags' => ['flights']]]]], 1, 0],
        ];

        foreach ($cases as $index => [$openapi, $document, $expectedOperations, $expectedResponses]) {
            $spec = $this->writeSpec("optional-{$index}.json", (string) json_encode(
                ['openapi' => $openapi, 'info' => ['title' => 'Test', 'version' => '1']] + $document,
                JSON_THROW_ON_ERROR,
            ));
            $report = $this->runJsonDoctor($spec, $exit);

            $this->assertSame(DoctorCommand::EXIT_OK, $exit, "case {$index}");
            $this->assertSame([], $report['issues'], "case {$index}");
            $this->assertSame($expectedOperations, $report['summary']['operations'], "case {$index}");
            $this->assertSame($expectedResponses, $report['summary']['responses'], "case {$index}");
        }
    }

    #[Test]
    public function omitted_paths_and_responses_stay_errors_in_openapi_30_as_does_an_explicit_null(): void
    {
        $cases = [
            ['3.0.3', [], '`paths` must be an object, got null.'],
            ['3.0.3', ['paths' => ['/pets' => ['get' => []]]], 'Operation `GET /pets` has an invalid `responses` object: got null.'],
            ['3.1.0', ['paths' => null], '`paths` must be an object, got null.'],
            ['3.1.0', ['paths' => ['/pets' => ['get' => ['responses' => null]]]], 'Operation `GET /pets` has an invalid `responses` object: got null.'],
        ];

        foreach ($cases as $index => [$openapi, $document, $expectedMessage]) {
            $spec = $this->writeSpec("required-{$index}.json", (string) json_encode(
                ['openapi' => $openapi, 'info' => ['title' => 'Test', 'version' => '1']] + $document,
                JSON_THROW_ON_ERROR,
            ));
            $report = $this->runJsonDoctor($spec, $exit);

            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, "case {$index}");
            $this->assertSame('structure', $report['issues'][0]['category'], "case {$index}");
            $this->assertSame($expectedMessage, $report['issues'][0]['message'], "case {$index}");
        }
    }

    #[Test]
    public function path_templates_the_runtime_matcher_rejects_are_structure_errors(): void
    {
        $cases = [
            '/v/{a}{b}' => "Adjacent path placeholders with no literal between them in spec path '/v/{a}{b}'",
            '/v/{id}-{id}' => "Duplicate path placeholder name 'id' in spec path '/v/{id}-{id}'",
            '/a/{id}/b/{id}' => "Duplicate path placeholder name 'id' in spec path '/a/{id}/b/{id}'",
        ];

        foreach ($cases as $template => $expectedMessage) {
            $paths = [$template => ['get' => ['responses' => ['200' => ['description' => 'OK']]]]];
            $spec = $this->writeSpec('template-' . md5($template) . '.json', (string) json_encode([
                'openapi' => '3.2.0',
                'info' => ['title' => 'Test', 'version' => '1'],
                'paths' => $paths,
            ], JSON_THROW_ON_ERROR));

            $report = $this->runJsonDoctor($spec, $exit);

            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, $template);
            $this->assertSame('structure', $report['issues'][0]['category'], $template);
            $this->assertStringContainsString($expectedMessage, $report['issues'][0]['message'], $template);
        }
    }

    #[Test]
    public function doctor_and_runtime_matcher_agree_on_path_templates(): void
    {
        $templates = ['/report.{format}', '/v/{a}-{b}', '/files/{name}.{ext}', '/v/{a}{b}', '/v/{id}-{id}'];

        foreach ($templates as $template) {
            try {
                $runtimeAccepts = (new OpenApiPathMatcher([$template]))->match((string) preg_replace('/\{[^{}]+\}/', 'xy', $template)) === $template;
            } catch (InvalidArgumentException) {
                $runtimeAccepts = false;
            }

            $spec = $this->writeSpec('agree-' . md5($template) . '.json', (string) json_encode([
                'openapi' => '3.2.0',
                'info' => ['title' => 'Test', 'version' => '1'],
                'paths' => [$template => ['get' => ['responses' => ['200' => ['description' => 'OK']]]]],
            ], JSON_THROW_ON_ERROR));
            $this->runJsonDoctor($spec, $exit);

            $this->assertSame($runtimeAccepts, $exit === DoctorCommand::EXIT_OK, $template);
        }
    }

    #[Test]
    public function request_body_structure_matches_runtime_even_without_responses(): void
    {
        $cases = [
            ['oops', 'requestBody'],
            [['content' => 'oops'], 'requestBody.content'],
            [['content' => ['application/json' => 'oops']], 'requestBody.content["application/json"]'],
            [['content' => ['application/json' => ['schema' => null]]], 'requestBody.content["application/json"].schema'],
            [['content' => ['application/json' => ['schema' => [['type' => 'string']]]]], 'requestBody.content["application/json"].schema'],
            [['content' => ['application/json' => ['itemSchema' => 'oops']]], 'requestBody.content["application/json"].itemSchema'],
            [['content' => ['multipart/form-data' => ['encoding' => null]]], 'requestBody.content["multipart/form-data"].encoding'],
            [['content' => ['multipart/form-data' => ['encoding' => ['file' => 'oops']]]], 'requestBody.content["multipart/form-data"].encoding["file"]'],
        ];
        $validator = new RequestBodyValidator(new SchemaValidatorRunner(20));

        foreach ($cases as $index => [$body, $location]) {
            $operation = ['requestBody' => $body];
            $spec = $this->writeSpec("request-malformed-{$index}.json", (string) json_encode([
                'openapi' => '3.1.0',
                'info' => ['title' => 'Test', 'version' => '1'],
                'paths' => ['/pets' => ['post' => $operation]],
            ], JSON_THROW_ON_ERROR));
            $runtime = $validator->validate('test', 'POST', '/pets', $operation, DecodedBody::absent(), 'application/json', OpenApiVersion::V3_1);
            $this->assertCount(1, $runtime->errors);
            $this->assertStringContainsString($location, $runtime->errors[0]);

            $report = $this->runJsonDoctor($spec, $exit);
            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, "case {$index}");
            $this->assertSame('structure', $report['issues'][0]['category']);
            $this->assertStringContainsString($location, $report['issues'][0]['message']);
        }
    }

    #[Test]
    public function doctor_collects_all_malformed_request_media_nodes(): void
    {
        $spec = $this->writeSpec('request-multiple.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['post' => ['requestBody' => ['content' => [
                'application/json' => ['schema' => 'oops', 'itemSchema' => null],
                'multipart/form-data' => ['encoding' => ['first' => 'oops', 'second' => null]],
                'text/plain' => 'oops',
            ]]]]],
        ], JSON_THROW_ON_ERROR));
        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertCount(5, $report['issues']);
        $this->assertSame(['structure', 'structure', 'structure', 'structure', 'structure'], array_column($report['issues'], 'category'));
    }

    #[Test]
    public function output_file_receives_the_same_bytes_as_stdout(): void
    {
        $spec = $this->writeSpec('openapi.json', $this->validSpec('/pets'));

        foreach (['json', 'text'] as $format) {
            $stdout = '';
            $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$stdout): void {
                $stdout .= $message;
            });
            $this->assertSame(DoctorCommand::EXIT_OK, $command->run(['specs' => [$spec], 'format' => $format]));
            $expected = $stdout;

            $stdout = '';
            $file = $this->workDir . '/doctor.' . $format;
            $this->assertSame(DoctorCommand::EXIT_OK, $command->run(['specs' => [$spec], 'format' => $format, 'output_file' => $file]));
            $this->assertSame('', $stdout, $format);
            $this->assertSame($expected, file_get_contents($file), $format);
        }
    }

    #[Test]
    public function unwritable_output_file_is_a_usage_error(): void
    {
        $spec = $this->writeSpec('openapi.json', $this->validSpec('/pets'));
        $stderr = '';
        $command = new DoctorCommand(
            stdoutWriter: static fn(string $message): null => null,
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );

        $exit = $command->run(['specs' => [$spec], 'output_file' => $this->workDir . '/missing-dir/doctor.json']);

        $this->assertSame(DoctorCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('[OpenAPI Doctor] [GSO010] Cannot write --output-file: ', $stderr);
        $this->assertStringContainsString(DoctorCommand::usage(), $stderr);
    }

    #[Test]
    public function emit_config_round_trips_through_gesso_config(): void
    {
        $front = $this->writeSpec('front.json', $this->validSpec('/pets'));
        $admin = $this->writeSpec('admin.json', $this->validSpec('/users'));
        $options = [
            'specs' => [$front, $admin],
            'strip_prefixes' => ['/api'],
            'acknowledged_unvalidatable_schemes' => ['A&B'],
        ];

        [$exit, $stdout] = $this->runDoctor($options + ['emit_config' => true]);
        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $configPath = $this->writeSpec('gesso.php', $stdout);
        $config = GessoConfig::load($configPath);

        [, $snippetReport] = $this->runDoctor($options + ['phpunit_snippet' => true, 'format' => 'json']);
        $snippet = json_decode($snippetReport, true, flags: JSON_THROW_ON_ERROR)['phpunit'];
        // The snippet carries the same gesso.php, after the bare extension XML.
        $this->assertStringEndsWith($stdout, $snippet);

        $this->assertSame(realpath($this->workDir), $config->string('spec.base_path'));
        $this->assertSame(['front', 'admin'], $config->strings('spec.names'));
        $this->assertSame(['/api'], $config->strings('spec.strip_prefixes'));
        // No XML escaping leaks into the PHP source.
        $this->assertSame(['A&B'], $config->strings('validation.acknowledged_unvalidatable_schemes'));
    }

    #[Test]
    public function a_run_without_flags_reads_the_emitted_gesso_php_and_reports_the_same(): void
    {
        // Issue #660: `doctor --emit-config > gesso.php`, then `doctor` alone.
        $this->writeSpec('front.json', $this->basicAuthSpec('/pets'));
        $this->writeSpec('admin.json', $this->basicAuthSpec('/users'));
        $flags = [
            'specs' => ['front.json', 'admin.json'],
            'strip_prefixes' => ['/api'],
            'acknowledged_unvalidatable_schemes' => ['ClientBasicAuth'],
            'format' => 'json',
        ];
        $cwd = (string) getcwd();
        chdir($this->workDir);

        try {
            [$exit, $flagged] = $this->runDoctor($flags);
            [, $config] = $this->runDoctor($flags + ['emit_config' => true]);
            file_put_contents('gesso.php', $config);

            [$configuredExit, $configured] = $this->runDoctor(['format' => 'json']);
            [, $reEmitted] = $this->runDoctor(['format' => 'json', 'emit_config' => true]);
        } finally {
            chdir($cwd);
        }

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame($exit, $configuredExit);
        $this->assertSame($flagged, $configured);
        $this->assertStringContainsString('acknowledged', $configured);
        $this->assertSame($config, $reEmitted);
    }

    #[Test]
    public function emit_config_redirected_into_the_default_gesso_php_succeeds(): void
    {
        // The shell creates and truncates `gesso.php` before doctor runs.
        $this->writeSpec('front.json', $this->validSpec('/pets'));
        $cwd = (string) getcwd();
        chdir($this->workDir);

        try {
            file_put_contents('gesso.php', '');
            [$exit, $stdout, $stderr] = $this->runDoctor(['specs' => ['front.json'], 'emit_config' => true]);
        } finally {
            chdir($cwd);
        }

        $this->assertSame(DoctorCommand::EXIT_OK, $exit, $stderr);
        $this->assertStringStartsWith('<?php', $stdout);
    }

    /** @param list<string> $specs */
    #[Test]
    #[TestWith([[], 'openapi'])]
    #[TestWith([['specs/front.json'], 'front'])]
    public function emit_config_redirected_into_gesso_php_knows_the_document_in_the_root(array $specs, string $name): void
    {
        mkdir($this->workDir . '/specs');
        $this->writeSpec('openapi.json', $this->validSpec('/pets'));
        $this->writeSpec('specs/front.json', $this->validSpec('/pets'));
        $cwd = (string) getcwd();
        chdir($this->workDir);

        try {
            file_put_contents('gesso.php', '');
            [$exit, $stdout, $stderr] = $this->runDoctor(['specs' => $specs, 'emit_config' => true]);
        } finally {
            chdir($cwd);
        }

        $this->assertSame(DoctorCommand::EXIT_OK, $exit, $stderr);
        $this->assertStringContainsString("'{$name}'", $stdout);
        $this->assertStringContainsString($name === 'front' ? "'base_path' => 'specs'" : "'base_path' => '.'", $stdout);
    }

    #[Test]
    public function an_explicit_spec_under_the_base_path_keeps_it_as_the_local_ref_root(): void
    {
        mkdir($this->workDir . '/specs/bundled', 0o777, true);
        file_put_contents($this->workDir . '/specs/schema.json', (string) json_encode(['type' => 'object'], JSON_THROW_ON_ERROR));
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => ['$ref' => '../schema.json']]],
            ]]]]],
        ];
        $front = $this->workDir . '/specs/bundled/front.json';
        file_put_contents($front, (string) json_encode($spec, JSON_THROW_ON_ERROR));
        $config = $this->writeSpec('gesso.php', <<<'PHP'
            <?php
            return ['spec' => ['base_path' => __DIR__ . '/specs', 'names' => ['bundled/front']]];
            PHP);

        [$fromConfig, , $configStderr] = $this->runDoctor(['config' => $config]);
        [$explicit, , $explicitStderr] = $this->runDoctor(['config' => $config, 'specs' => [$front]]);

        $this->assertSame(DoctorCommand::EXIT_OK, $fromConfig, $configStderr);
        $this->assertSame(DoctorCommand::EXIT_OK, $explicit, $explicitStderr);
    }

    #[Test]
    public function a_config_spec_name_that_leaves_the_base_path_is_an_error(): void
    {
        // The runtime loader rejects `..` names; doctor must not pass them.
        mkdir($this->workDir . '/specs');
        $this->writeSpec('front.json', $this->validSpec('/pets'));
        $config = $this->writeSpec('gesso.php', <<<'PHP'
            <?php
            return ['spec' => ['base_path' => __DIR__ . '/specs', 'names' => ['../front']]];
            PHP);

        [$exit, $stdout] = $this->runDoctor(['config' => $config, 'format' => 'json']);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertStringContainsString('leaves spec.base_path', $stdout);
    }

    #[Test]
    public function a_spec_outside_the_base_path_does_not_unroot_the_specs_inside_it(): void
    {
        mkdir($this->workDir . '/specs/bundled', 0o777, true);
        file_put_contents($this->workDir . '/specs/schema.json', (string) json_encode(['type' => 'object'], JSON_THROW_ON_ERROR));
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => ['$ref' => '../schema.json']]],
            ]]]]],
        ];
        $inside = $this->workDir . '/specs/bundled/front.json';
        file_put_contents($inside, (string) json_encode($spec, JSON_THROW_ON_ERROR));
        $outside = $this->writeSpec('other.json', $this->validSpec('/users'));
        $config = $this->writeSpec('gesso.php', <<<'PHP'
            <?php
            return ['spec' => ['base_path' => __DIR__ . '/specs', 'names' => ['bundled/front']]];
            PHP);

        [$exit, , $stderr] = $this->runDoctor(['config' => $config, 'specs' => [$inside, $outside]]);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit, $stderr);
    }

    #[Test]
    public function the_phpunit_snippet_uses_the_inherited_base_path_for_nested_names(): void
    {
        mkdir($this->workDir . '/specs/bundled', 0o777, true);
        file_put_contents($this->workDir . '/specs/bundled/front.json', $this->validSpec('/pets'));
        $config = $this->writeSpec('gesso.php', <<<'PHP'
            <?php
            return ['spec' => ['base_path' => __DIR__ . '/specs', 'names' => ['bundled/front']]];
            PHP);

        [$exit, $stdout] = $this->runDoctor(['config' => $config, 'phpunit_snippet' => true, 'format' => 'json']);
        $snippet = (string) json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)['phpunit'];

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertStringContainsString("'names' => ['bundled/front']", $snippet);
        $this->assertStringContainsString("/specs',", $snippet);
        $this->assertStringNotContainsString("specs/bundled'", $snippet);
    }

    #[Test]
    public function explicit_flags_win_over_the_config_file(): void
    {
        $this->writeSpec('front.json', $this->basicAuthSpec('/pets'));
        $admin = $this->writeSpec('admin.json', $this->basicAuthSpec('/users'));
        $config = $this->writeSpec('gesso.php', <<<'PHP'
            <?php
            return [
                'spec' => ['base_path' => __DIR__, 'names' => ['front'], 'strip_prefixes' => ['/api']],
                'validation' => ['acknowledged_unvalidatable_schemes' => ['ClientBasicAuth']],
            ];
            PHP);

        [$exit, $stdout] = $this->runDoctor([
            'config' => $config,
            'specs' => [$admin],
            'acknowledged_unvalidatable_schemes' => ['Ghost'],
            'format' => 'json',
        ]);
        $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame(['admin'], array_column($report['specs'], 'name'));
        $this->assertStringContainsString('Ghost', $stdout);
        $this->assertStringNotContainsString('acknowledged as unvalidatable', $stdout);

        // Without the flags, the file supplies both lists.
        [, $stdout] = $this->runDoctor(['config' => $config, 'format' => 'json']);
        $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['front'], array_column($report['specs'], 'name'));
        $this->assertStringNotContainsString('Ghost', $stdout);
        $this->assertStringContainsString('acknowledged as unvalidatable', $stdout);
    }

    #[Test]
    public function a_missing_or_empty_explicit_config_is_a_usage_error(): void
    {
        [$exit, , $stderr] = $this->runDoctor(['config' => $this->workDir . '/gesso.php']);
        $this->assertSame(DoctorCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('Gesso configuration file not found', $stderr);

        [$exit, , $stderr] = $this->runDoctor(['config' => '']);
        $this->assertSame(DoctorCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('--config must name a gesso.php file', $stderr);

        // The conventional ./gesso.php being absent changes nothing.
        $cwd = (string) getcwd();
        chdir($this->workDir);

        try {
            [$exit, , $stderr] = $this->runDoctor([]);
        } finally {
            chdir($cwd);
        }
        $this->assertSame(DoctorCommand::EXIT_USAGE, $exit);
        $this->assertStringContainsString('At least one --spec is required.', $stderr);
    }

    #[Test]
    public function emit_config_writes_a_portable_base_path_for_specs_in_the_working_directory(): void
    {
        $this->writeSpec('front.json', $this->validSpec('/pets'));
        $cwd = (string) getcwd();
        chdir($this->workDir);

        try {
            [, $stdout] = $this->runDoctor(['specs' => ['front.json'], 'emit_config' => true]);
        } finally {
            chdir($cwd);
        }

        $this->assertStringContainsString("'base_path' => '.',", $stdout);
    }

    #[Test]
    public function emit_config_sends_the_report_to_stderr_and_only_php_to_stdout(): void
    {
        $spec = $this->writeSpec('front.json', $this->validSpec('/pets'));

        [$exit, $stdout, $stderr] = $this->runDoctor(['specs' => [$spec], 'emit_config' => true]);
        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertStringStartsWith("<?php\n", $stdout);
        $this->assertStringContainsString('OpenAPI Doctor: COMPATIBLE', $stderr);
        $this->assertStringNotContainsString("'validation'", $stdout);

        [, $stdout, $stderr] = $this->runDoctor(['specs' => [$spec], 'emit_config' => true, 'format' => 'json']);
        $this->assertStringStartsWith("<?php\n", $stdout);
        $this->assertSame('ok', json_decode($stderr, true, flags: JSON_THROW_ON_ERROR)['status']);

        // --output-file keeps receiving the report; stdout still carries only the PHP.
        $reportFile = $this->workDir . '/doctor.txt';
        [, $stdout, $stderr] = $this->runDoctor(['specs' => [$spec], 'emit_config' => true, 'output_file' => $reportFile]);
        $this->assertStringStartsWith("<?php\n", $stdout);
        $this->assertSame('', $stderr);
        $this->assertStringContainsString('OpenAPI Doctor: COMPATIBLE', (string) file_get_contents($reportFile));
    }

    #[Test]
    public function emit_config_emits_nothing_when_the_spec_is_rejected(): void
    {
        $spec = $this->writeSpec('broken.json', $this->specWithResponse('not-an-object'));

        [$exit, $stdout, $stderr] = $this->runDoctor(['specs' => [$spec], 'emit_config' => true]);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString('OpenAPI Doctor: FAILED', $stderr);
    }

    #[Test]
    public function emit_config_refuses_specs_in_different_directories(): void
    {
        $front = $this->writeSpec('front.json', $this->validSpec('/pets'));
        mkdir($this->workDir . '/admin');
        $admin = $this->workDir . '/admin/admin.json';
        file_put_contents($admin, $this->validSpec('/users'));

        try {
            [$exit, $stdout, $stderr] = $this->runDoctor(['specs' => [$front, $admin], 'emit_config' => true]);
        } finally {
            @unlink($admin);
            @rmdir($this->workDir . '/admin');
        }

        $this->assertSame(DoctorCommand::EXIT_USAGE, $exit);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString('--local-ref-root', $stderr);
    }

    public function response_encoding_structure_is_checked_only_on_openapi_3_2(): void
    {
        // Mirrors ResponseSchemaResolver: 3.2 applies `encoding` to response
        // form media types, 3.0 / 3.1 scope it to request bodies.
        $fixtures = __DIR__ . '/../../fixtures/specs/';

        $v32 = $this->runJsonDoctor($fixtures . 'form-response-3.2.json', $exit);
        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $structure = array_values(array_filter($v32['issues'], static fn(array $issue): bool => $issue['category'] === 'structure'));
        $this->assertCount(1, $structure);
        $this->assertStringContainsString('.encoding', $structure[0]['message']);

        $v31 = $this->runJsonDoctor($fixtures . 'form-response.json', $exit);
        $this->assertNotContains('structure', array_column($v31['issues'], 'category'));
    }

    #[Test]
    public function does_not_report_a_cookie_parameter_runtime_validation_checks(): void
    {
        $parameter = ['name' => 'session', 'in' => 'cookie', 'required' => true, 'schema' => ['type' => 'integer']];
        $spec = $this->operationSpec(['parameters' => [$parameter]]);
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);

        // Runtime rejects the request without the required cookie.
        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'GET', '/pets', [], [], DecodedBody::absent());
        $this->assertSame(['request.parameter.cookie'], array_map(static fn(ValidationIssue $issue): string => $issue->category, $result->issues()));
    }

    #[Test]
    public function reports_a_parameter_declared_with_non_json_content(): void
    {
        // A path-level parameter is merged into the operation as at runtime.
        $parameter = ['name' => 'filter', 'in' => 'query', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]];
        $this->assertSkippedFeature(
            $this->operationSpec([], pathParameters: [$parameter]),
            ['query.filter', 'GET /pets', '`text/plain`'],
        );

        $result = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'GET', '/pets', ['filter' => 'x'], [], DecodedBody::absent());
        $this->assertTrue($result->isSkipped());
    }

    #[Test]
    public function does_not_report_a_parameter_declared_with_json_content(): void
    {
        $parameter = ['name' => 'filter', 'in' => 'query', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]];
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($this->operationSpec(['parameters' => [$parameter]]), JSON_THROW_ON_ERROR)), $exit);
        OpenApiSpecLoader::configure($this->workDir);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);
        $result = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'GET', '/pets', ['filter' => 'not-json'], [], DecodedBody::absent());
        $this->assertFalse($result->isValid());
    }

    #[Test]
    public function reports_a_malformed_content_parameter_as_a_structure_error(): void
    {
        $parameter = ['name' => 'filter', 'in' => 'query', 'schema' => ['type' => 'string'], 'content' => ['application/json' => ['schema' => ['type' => 'object']]]];
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($this->operationSpec(['parameters' => [$parameter]]), JSON_THROW_ON_ERROR)), $exit);
        OpenApiSpecLoader::configure($this->workDir);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame([['error', 'structure']], array_map(static fn(array $issue): array => [$issue['severity'], $issue['category']], $report['issues']));
        $this->assertStringContainsString("'query.filter'", $report['issues'][0]['message']);
        $result = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'GET', '/pets', [], [], DecodedBody::absent());
        $this->assertFalse($result->isValid());
    }

    /**
     * OAS 3.2.1 §4.12.2.2: "`explode`: false is invalid with `in`: cookie
     * (both `style`: form and `style`: cookie)". It only changes an array or
     * object, so only those fail, only in 3.2, and doctor and runtime agree on
     * every combination (#889).
     */
    #[Test]
    public function doctor_and_runtime_agree_on_cookie_explode_false(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/specs/cookie-explode-matrix.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($fixture);
        $this->assertIsArray($fixture['paths']);
        $this->assertCount(18, $fixture['paths']);

        foreach (['3.0.3', '3.1.0', '3.2.0'] as $openapi) {
            $report = $this->runJsonDoctor($this->writeSpec('matrix.json', (string) json_encode(['openapi' => $openapi] + $fixture, JSON_THROW_ON_ERROR)), $exit);
            OpenApiSpecLoader::configure($this->workDir);
            $expected = [];
            foreach ($fixture['paths'] as $path => $_) {
                $path = (string) $path;
                // `style: cookie` exists only in 3.2 (#958).
                $invalid = $openapi === '3.2.0'
                    ? str_ends_with($path, '/false') && !str_contains($path, '/scalar/')
                    : str_starts_with($path, '/cookie/');
                if ($invalid) {
                    $expected[] = ['error', 'structure', $path];
                }

                $result = (new OpenApiRequestValidator())->validateWithoutRecording('matrix', 'GET', $path, [], [], DecodedBody::absent());
                $this->assertSame(!$invalid, $result->isValid(), "{$openapi} {$path}: {$result->errorMessage()}");
                if ($invalid) {
                    $this->assertSame(['request.spec'], array_map(static fn(ValidationIssue $issue): string => $issue->category, $result->issues()), "{$openapi} {$path}");
                }
            }
            OpenApiSpecLoader::reset();

            $actual = array_map(static fn(array $issue): array => [$issue['severity'], $issue['category'], (string) preg_replace('/^.* for GET (\S+): .*$/s', '$1', $issue['message'])], $report['issues']);
            $this->assertSame($expected, $actual, $openapi);
            $this->assertSame($expected === [] ? DoctorCommand::EXIT_OK : DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, $openapi);
        }
    }

    /**
     * The Parameter Object style values table (OAS 3.0.4, 3.1.2, 3.2.0
     * §4.7.12.4 / §4.8.12.4 / §4.12.2.4): a schema parameter's `style` must be
     * allowed for its `in`, and `style: cookie` exists only in 3.2. Doctor
     * reports each disallowed pair and request validation rejects it (#958).
     */
    #[Test]
    public function doctor_and_runtime_agree_on_parameter_style_locations(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/specs/parameter-style-locations.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($fixture);
        $this->assertIsArray($fixture['paths']);
        $this->assertCount(38, $fixture['paths']);
        $valid = [
            '/path/simple/{v}', '/path/label/{v}', '/path/matrix/{v}',
            '/header/simple',
            '/query/form', '/query/spaceDelimited', '/query/pipeDelimited', '/query/deepObject', '/query/no-style',
            '/cookie/form',
            '/override', '/content',
        ];
        $requestPaths = ['/path/simple/{v}' => '/path/simple/x', '/path/label/{v}' => '/path/label/.x', '/path/matrix/{v}' => '/path/matrix/;v=x'];

        foreach (['3.0.3', '3.1.0', '3.2.0'] as $openapi) {
            $report = $this->runJsonDoctor($this->writeSpec('styles.json', (string) json_encode(['openapi' => $openapi] + $fixture, JSON_THROW_ON_ERROR)), $exit);
            OpenApiSpecLoader::configure($this->workDir);
            $expected = [];
            foreach ($fixture['paths'] as $path => $_) {
                $path = (string) $path;
                $invalid = !in_array($path, $valid, true) && !($path === '/cookie/cookie' && $openapi === '3.2.0');
                if ($invalid) {
                    $expected[] = ['error', 'structure', $path];
                }

                $result = (new OpenApiRequestValidator())->validateWithoutRecording('styles', 'GET', $requestPaths[$path] ?? $path, [], [], DecodedBody::absent());
                $this->assertSame(!$invalid, $result->isValid(), "{$openapi} {$path}: {$result->errorMessage()}");
                if ($invalid) {
                    // A dropped path parameter also leaves its placeholder undeclared.
                    $categories = str_starts_with($path, '/path/') ? ['request.spec', 'request.parameter.path'] : ['request.spec'];
                    $this->assertSame($categories, array_map(static fn(ValidationIssue $issue): string => $issue->category, $result->issues()), "{$openapi} {$path}");
                }
            }
            OpenApiSpecLoader::reset();

            $actual = array_map(static fn(array $issue): array => [$issue['severity'], $issue['category'], (string) preg_replace('/^.* for GET (\S+): .*$/s', '$1', $issue['message'])], $report['issues']);
            $this->assertSame($expected, $actual, $openapi);
            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, $openapi);
        }
    }

    /**
     * A Header Object's `style`, "if used, MUST be limited to `simple`" (OAS
     * 3.0.4 §4.7.21, 3.1.1 §4.8.21, 3.2.0 §4.21), and its `explode` is a
     * boolean. Doctor reports each disallowed declaration on a response header
     * and response header validation rejects it (#964). A `content` header has
     * no style, and a `Content-Type` entry is ignored; the `text/plain` schema
     * of the `content` header is not validated, so doctor reports it skipped
     * (#991).
     */
    #[Test]
    public function doctor_and_runtime_agree_on_response_header_styles(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/specs/response-header-styles.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($fixture);
        $this->assertIsArray($fixture['paths']);
        $this->assertCount(14, $fixture['paths']);
        $valid = ['/style/simple', '/no-style', '/content', '/content-type'];

        foreach (['3.0.3', '3.1.0', '3.2.0'] as $openapi) {
            $report = $this->runJsonDoctor($this->writeSpec('headers.json', (string) json_encode(['openapi' => $openapi] + $fixture, JSON_THROW_ON_ERROR)), $exit);
            OpenApiSpecLoader::configure($this->workDir);
            $expected = [];
            foreach ($fixture['paths'] as $path => $_) {
                $path = (string) $path;
                $invalid = !in_array($path, $valid, true);
                if ($invalid) {
                    $expected[] = ['error', 'structure', $path];
                } elseif ($path === '/content') {
                    $expected[] = ['skipped', 'feature', $path];
                }

                $result = (new OpenApiResponseValidator(new StrictRequiredTracker()))->validateWithoutRecording('headers', 'GET', $path, 200, DecodedBody::absent(), null, ['X-V' => 'a', 'Content-Type' => 'text/plain']);
                $this->assertSame(!$invalid, $result->isValid(), "{$openapi} {$path}: {$result->errorMessage()}");
                if ($invalid) {
                    $this->assertSame(['response.header'], array_map(static fn(ValidationIssue $issue): string => $issue->category, $result->issues()), "{$openapi} {$path}");
                    $this->assertStringContainsString('[response-header.X-V] Malformed header definition: ', $result->errorMessage(), "{$openapi} {$path}");
                }
            }
            OpenApiSpecLoader::reset();

            $actual = array_map(static fn(array $issue): array => [$issue['severity'], $issue['category'], (string) preg_replace('/^.* for GET (\S+) response .*$/s', '$1', $issue['message'])], $report['issues']);
            $this->assertSame($expected, $actual, $openapi);
            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, $openapi);
        }
    }

    /**
     * Response header validation rejects a `headers` value or header entry
     * that is not an object, a required header with neither `schema` nor
     * `content`, and a `content` map without exactly one media type or
     * alongside `schema`, so doctor reports each of them (#985, #991). A
     * `text/plain` `content` header is checked for presence only, which doctor
     * reports as skipped. An all-digit header name decodes to an integer key
     * and still validates.
     */
    #[Test]
    public function doctor_and_runtime_agree_on_response_header_definitions(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/specs/response-header-definitions.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($fixture);
        $this->assertIsArray($fixture['paths']);
        $this->assertCount(16, $fixture['paths']);
        $valid = ['/required/content', '/optional/no-schema', '/optional/content', '/required/schema', '/headers/null', '/numeric-name'];
        $skipped = ['/required/content', '/optional/content'];
        $headers = ['X-V' => 'a', '123' => 'a'];

        foreach (['3.0.3', '3.1.0', '3.2.0'] as $openapi) {
            $report = $this->runJsonDoctor($this->writeSpec('headers.json', (string) json_encode(['openapi' => $openapi] + $fixture, JSON_THROW_ON_ERROR)), $exit);
            OpenApiSpecLoader::configure($this->workDir);
            $validator = new OpenApiResponseValidator(new StrictRequiredTracker());
            $expected = [];
            foreach ($fixture['paths'] as $path => $_) {
                $path = (string) $path;
                $invalid = !in_array($path, $valid, true);
                if ($invalid) {
                    $expected[] = ['error', 'structure', $path];
                } elseif (in_array($path, $skipped, true)) {
                    $expected[] = ['skipped', 'feature', $path];
                }

                $result = $validator->validateWithoutRecording('headers', 'GET', $path, 200, DecodedBody::absent(), null, $headers);
                $this->assertSame(!$invalid, $result->isValid(), "{$openapi} {$path}: {$result->errorMessage()}");
                if ($invalid) {
                    $this->assertSame(['response.header'], array_map(static fn(ValidationIssue $issue): string => $issue->category, $result->issues()), "{$openapi} {$path}");
                }
            }

            $missing = $validator->validateWithoutRecording('headers', 'GET', '/numeric-name', 200, DecodedBody::absent(), null, ['123' => 'b']);
            $this->assertStringContainsString('[response-header.123]', $missing->errorMessage(), $openapi);
            OpenApiSpecLoader::reset();

            $actual = array_map(static fn(array $issue): array => [$issue['severity'], $issue['category'], (string) preg_replace('/^.* for GET (\S+) response .*$/s', '$1', $issue['message'])], $report['issues']);
            $this->assertSame($expected, $actual, $openapi);
            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, $openapi);
        }
    }

    /**
     * Response headers declared with a JSON `content` media type, or with one
     * that declares no schema, are enforced as runtime validates them; only the
     * `text/plain` schema it cannot evaluate is reported (#991).
     */
    #[Test]
    public function doctor_reports_nothing_for_json_content_response_headers(): void
    {
        foreach (['3.0', '3.1'] as $version) {
            $spec = json_decode((string) file_get_contents(__DIR__ . "/../../fixtures/specs/response-header-content-{$version}.json"), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($spec);

            $messages = $this->assertSkippedFeature($spec, ['/text/required', '`text/plain`']);
            $this->assertCount(1, $messages, $version);
        }
    }

    /** A 3.2 sequential key the runtime decodes is enforced, so doctor stays quiet (#774). */
    #[Test]
    public function an_item_schema_stream_the_runtime_decodes_is_not_reported(): void
    {
        $content = ['text/event-stream' => ['itemSchema' => ['type' => 'object', 'required' => ['event']]]];
        $operation = ['requestBody' => ['content' => ['application/jsonl' => ['itemSchema' => ['type' => 'object']]]]];
        foreach ([$this->responseSpec($content, '3.2.0'), $this->operationSpec($operation, '3.2.0', 'post')] as $spec) {
            $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);
            $this->assertSame(DoctorCommand::EXIT_OK, $exit);
            $this->assertSame([], $report['issues']);
        }

        $this->writeSpec('parity.json', (string) json_encode($this->responseSpec($content, '3.2.0'), JSON_THROW_ON_ERROR));
        OpenApiSpecLoader::configure($this->workDir);
        $this->assertFalse($this->runtimeResponse("data: x\n\n", 'text/event-stream')->isValid());
    }

    #[Test]
    public function reports_an_item_schema_stream_the_runtime_skips(): void
    {
        $this->assertSkippedFeature(
            $this->responseSpec(['multipart/mixed' => ['itemSchema' => ['type' => 'object']]], '3.2.0'),
            ['multipart/mixed', 'GET /pets response 200', 'items are not decoded'],
        );
        $this->assertTrue($this->runtimeResponse('--b--', 'multipart/mixed; boundary=b')->isSkipped());

        $operation = ['requestBody' => ['content' => ['application/json' => ['itemSchema' => ['type' => 'object']]]]];
        $this->assertSkippedFeature($this->operationSpec($operation, '3.2.0', 'post'), ['application/json', 'POST /pets request body', 'itemSchema']);
        $result = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'POST', '/pets', [], [], DecodedBody::present('1'), 'application/json');
        $this->assertTrue($result->isSkipped());
    }

    #[Test]
    public function a_range_key_with_item_schema_names_the_bodies_it_validates(): void
    {
        $this->assertSkippedFeature(
            $this->responseSpec(['application/*' => ['itemSchema' => ['type' => 'object']]], '3.2.0'),
            ['application/*', 'only from a JSON Lines'],
        );
    }

    #[Test]
    public function an_item_schema_key_inside_an_example_is_data(): void
    {
        $spec = $this->responseSpec(['application/json' => [
            'schema' => ['type' => 'object'],
            'example' => ['itemSchema' => ['$schema' => 'https://example.test/unknown-dialect']],
        ]], '3.2.0');
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);

        // A header named `x-…` is a map entry, not an extension.
        $spec = $this->operationSpec(['responses' => ['200' => ['description' => 'ok', 'headers' => [
            'x-trace-id' => ['schema' => ['$schema' => 'https://example.test/unknown-dialect', 'type' => 'string']],
        ]]]], '3.2.0');
        $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);
        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
    }

    #[Test]
    public function an_unsupported_inline_item_schema_dialect_is_an_error(): void
    {
        $spec = $this->responseSpec(['application/jsonl' => ['itemSchema' => ['$schema' => 'https://example.test/unknown-dialect', 'type' => 'object']]], '3.2.0');
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame('error', $report['issues'][0]['severity']);
    }

    #[Test]
    public function a_json_media_type_key_with_parameters_is_enforced(): void
    {
        $schema = ['type' => 'object', 'required' => ['id']];
        $content = ['application/json; charset=utf-8' => ['schema' => $schema]];
        $stream = ['application/jsonl; charset=utf-8' => ['itemSchema' => ['type' => 'object']]];
        foreach ([
            $this->responseSpec($content),
            $this->operationSpec(['requestBody' => ['content' => $content]], method: 'post'),
            $this->responseSpec($stream, '3.2.0'),
        ] as $spec) {
            $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);
            $this->assertSame(DoctorCommand::EXIT_OK, $exit);
            $this->assertSame([], $report['issues']);
        }
    }

    #[Test]
    public function reports_a_non_json_response_schema(): void
    {
        $this->assertSkippedFeature(
            $this->responseSpec(['application/xml' => ['schema' => ['type' => 'object']]]),
            ['application/xml', 'GET /pets response 200', 'non-JSON schema'],
        );

        $this->assertTrue($this->runtimeResponse('<pet/>', 'application/xml')->isSkipped());
    }

    #[Test]
    public function reports_the_non_json_bodies_an_application_range_matches(): void
    {
        $this->assertSkippedFeature(
            $this->responseSpec(['application/*' => ['schema' => ['type' => 'object']]]),
            ['application/*', 'GET /pets response 200', 'non-JSON body'],
        );

        $this->assertTrue($this->runtimeResponse('<pet/>', 'application/xml')->isSkipped());
        $this->assertFalse($this->runtimeResponse('[]', 'application/json')->isValid());
    }

    #[Test]
    public function reports_a_non_json_request_body_schema(): void
    {
        $operation = ['requestBody' => ['content' => ['text/plain' => ['schema' => ['type' => 'string']]]]];
        $this->assertSkippedFeature($this->operationSpec($operation, method: 'post'), ['text/plain', 'POST /pets request body', 'non-JSON schema']);

        $result = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'POST', '/pets', [], [], DecodedBody::present('hello'), 'text/plain');
        $this->assertTrue($result->isSkipped());
    }

    #[Test]
    public function reports_a_multipart_response(): void
    {
        $this->assertSkippedFeature(
            $this->responseSpec(['multipart/form-data' => ['schema' => ['type' => 'object']]]),
            ['multipart/form-data', 'GET /pets response 200', 'multipart response'],
        );

        $this->assertTrue($this->runtimeResponse('--b--', 'multipart/form-data; boundary=b')->isSkipped());
    }

    #[Test]
    public function inspects_and_counts_webhooks_and_callbacks_as_operations(): void
    {
        $spec = $this->operationSpec(['callbacks' => ['onEvent' => [
            '{$request.body#/url}' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]],
            'x-note' => 'not an expression',
        ]]]);
        $spec['webhooks'] = ['newPet' => ['post' => ['responses' => ['200' => ['description' => 'ok'], '400' => ['description' => 'bad']]]]];
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);
        $this->assertSame(3, $report['summary']['operations']);
        $this->assertSame(4, $report['summary']['responses']);
    }

    #[Test]
    public function a_paths_extension_is_not_searched_for_callbacks(): void
    {
        $spec = $this->operationSpec([]);
        $spec['paths']['x-metadata'] = ['post' => ['callbacks' => 'disabled']];
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertNotContains('error', array_column($report['issues'], 'severity'));
    }

    #[Test]
    public function a_scalar_additional_operations_on_a_webhook_is_an_error_in_doctor_and_runtime(): void
    {
        $spec = $this->operationSpec([], '3.2.0');
        $spec['webhooks'] = ['w' => ['additionalOperations' => 42]];
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame([['error', 'structure']], array_map(static fn(array $issue): array => [$issue['severity'], $issue['category']], $report['issues']));
        $this->assertStringContainsString('#/webhooks/w', $report['issues'][0]['message']);

        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'COPY', '/', [], [], DecodedBody::absent(), target: OpenApiPathItem::webhook('w'));
        $this->assertSame('request.spec', $result->issues()[0]->category);
    }

    #[Test]
    public function a_malformed_paths_does_not_stop_webhook_inspection(): void
    {
        $spec = ['openapi' => '3.1.0', 'info' => ['title' => 'Test', 'version' => '1'], 'paths' => null, 'webhooks' => [
            'ok' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]],
            'bad' => 'not a path item',
        ]];
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $messages = array_column($report['issues'], 'message');
        $this->assertContains('`paths` must be an object, got null.', $messages);
        $this->assertContains('`webhooks["bad"]` must be an object, got string.', $messages);
        $this->assertSame(1, $report['summary']['operations']);
    }

    #[Test]
    public function a_nested_callback_is_the_one_callback_reported_as_skipped(): void
    {
        $spec = $this->operationSpec([]);
        $spec['webhooks'] = ['newPet' => ['post' => [
            'responses' => ['200' => ['description' => 'ok']],
            'callbacks' => ['inner' => ['{$request.body#/url}' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]]]],
        ]]];

        $this->assertSkippedFeature($spec, ['inner', 'POST #/webhooks/newPet', 'nested']);
    }

    #[Test]
    public function webhooks_in_an_openapi_3_0_document_are_reported_as_skipped(): void
    {
        $spec = $this->operationSpec([], '3.0.3');
        $spec['webhooks'] = ['newPet' => ['post' => ['responses' => ['200' => ['description' => 'ok']]]]];

        $this->assertSkippedFeature($spec, ['`webhooks`', 'OpenAPI 3.0']);
    }

    #[Test]
    public function a_path_parameter_under_a_webhook_is_a_structure_error_and_fails_at_runtime(): void
    {
        $report = $this->runJsonDoctor(__DIR__ . '/../../fixtures/specs/webhooks-callbacks-3.1.json', $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $errors = array_values(array_filter($report['issues'], static fn(array $issue): bool => $issue['severity'] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame('structure', $errors[0]['category']);
        $this->assertStringContainsString('`path.id` for POST #/webhooks/withPathParameter', $errors[0]['message']);
        // The nested callback on webhook `nested` is the one skipped feature.
        $skipped = array_values(array_filter($report['issues'], static fn(array $issue): bool => $issue['severity'] === 'skipped'));
        $this->assertCount(1, $skipped);
        $this->assertStringContainsString('POST #/webhooks/nested', $skipped[0]['message']);

        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        $result = (new OpenApiRequestValidator())->validateWithoutRecording('webhooks-callbacks-3.1', 'POST', '/', [], [], DecodedBody::absent(), target: OpenApiPathItem::webhook('withPathParameter'));
        $this->assertSame('request.parameter.path', $result->issues()[0]->category);
    }

    #[Test]
    public function every_malformed_webhook_or_callback_node_is_an_error_in_doctor_and_runtime(): void
    {
        $report = $this->runJsonDoctor(__DIR__ . '/../../fixtures/specs/webhooks-callbacks-malformed.json', $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $messages = array_column(array_filter($report['issues'], static fn(array $issue): bool => $issue['severity'] === 'error' && $issue['category'] === 'structure'), 'message');
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        $validator = new OpenApiRequestValidator();

        foreach ([
            'webhooks["scalarItem"]' => OpenApiPathItem::webhook('scalarItem'),
            'POST #/webhooks/scalarOperation' => OpenApiPathItem::webhook('scalarOperation'),
            'paths["/scalar-callbacks"].post.callbacks' => OpenApiPathItem::callback('POST', '/scalar-callbacks', 'onEvent', 'e'),
            'paths["/scalar-callback"].post.callbacks["onEvent"]' => OpenApiPathItem::callback('POST', '/scalar-callback', 'onEvent', 'e'),
            'paths["/scalar-expression"].post.callbacks["onEvent"]["{$request.body#/url}"]' => OpenApiPathItem::callback('POST', '/scalar-expression', 'onEvent', '{$request.body#/url}'),
        ] as $fragment => $target) {
            $this->assertCount(1, array_filter($messages, static fn(string $message): bool => str_contains($message, $fragment)), $fragment);
            $result = $validator->validateWithoutRecording('webhooks-callbacks-malformed', 'POST', '/', [], [], DecodedBody::absent(), target: $target);
            $this->assertSame('request.spec', $result->issues()[0]->category, $fragment);
        }
        $this->assertCount(5, $messages);

        $list = $this->runJsonDoctor(__DIR__ . '/../../fixtures/specs/webhooks-list-malformed.json', $exit);
        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame('`webhooks` must be an object, got list.', $list['issues'][0]['message']);
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
        $this->assertSame('request.spec', $validator->validateWithoutRecording('webhooks-list-malformed', 'POST', '/', [], [], DecodedBody::absent(), target: OpenApiPathItem::webhook('0'))->issues()[0]->category);
    }

    #[Test]
    public function enforced_parameters_and_media_types_add_no_diagnostics(): void
    {
        $object = ['type' => 'object'];
        $spec = $this->operationSpec([
            'parameters' => [['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            'requestBody' => ['content' => [
                'application/json' => ['schema' => $object],
                'multipart/form-data' => ['schema' => $object],
                'application/x-www-form-urlencoded' => ['schema' => $object],
                'application/octet-stream' => [],
            ]],
            'responses' => ['200' => ['description' => 'ok', 'content' => [
                'application/json' => ['schema' => $object, 'itemSchema' => $object],
                'application/problem+json' => ['schema' => $object],
                'application/x-www-form-urlencoded' => ['schema' => $object],
                'image/png' => [],
            ]], '204' => ['description' => 'none']],
        ], '3.2.0', 'post');
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame('ok', $report['status']);
        $this->assertSame([], $report['issues']);
    }

    #[Test]
    public function a_copied_example_is_reported_everywhere_and_a_shared_one_once(): void
    {
        $bad = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]];
        $media = ['application/json' => ['schema' => $bad, 'example' => ['n' => 'x']]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => [
                '/a' => ['post' => ['requestBody' => ['content' => $media], 'responses' => ['204' => ['description' => 'ok']]]],
                '/b' => ['post' => ['requestBody' => ['content' => $media], 'responses' => ['204' => ['description' => 'ok']]]],
                '/c' => ['post' => ['requestBody' => ['$ref' => '#/components/requestBodies/Shared'], 'responses' => ['204' => ['description' => 'ok']]]],
                '/d' => ['post' => ['requestBody' => ['$ref' => '#/components/requestBodies/Shared'], 'responses' => ['204' => ['description' => 'ok']]]],
                '/e' => ['post' => ['requestBody' => ['content' => ['application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/N', 'minimum' => 0, 'example' => 'not-a-number'],
                ]]], 'responses' => ['204' => ['description' => 'ok']]]],
            ],
            'components' => [
                'requestBodies' => ['Shared' => ['content' => $media]],
                'schemas' => ['N' => ['type' => 'integer']],
            ],
        ];
        $report = $this->runJsonDoctor($this->writeSpec('copies.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $pointers = array_column(array_filter($report['issues'], static fn(array $issue): bool => $issue['category'] === 'example'), 'pointer');
        $this->assertSame([
            '/components/requestBodies/Shared/content/application~1json/example',
            '/paths/~1a/post/requestBody/content/application~1json/example',
            '/paths/~1b/post/requestBody/content/application~1json/example',
            '/paths/~1e/post/requestBody/content/application~1json/schema/example',
        ], $pointers);
    }

    #[Test]
    #[DataProvider('provideDecimal_counts_agree_in_doctor_requests_and_responsesCases')]
    public function decimal_counts_agree_in_doctor_requests_and_responses(string $version, string $keyword, float $bound, mixed $good, mixed $bad): void
    {
        $content = ['application/json' => ['schema' => [$keyword => $bound], 'examples' => [
            'good' => ['value' => $good],
            'bad' => ['value' => $bad],
        ]]];
        $spec = $this->operationSpec([
            'requestBody' => ['content' => $content],
            'responses' => ['200' => ['description' => 'ok', 'content' => $content]],
        ], $version, 'post');
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', json_encode($spec, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)), $exit);
        $this->assertSame(DoctorCommand::EXIT_OK, $exit, json_encode($report['issues'], JSON_THROW_ON_ERROR));
        $this->assertSame([
            '/paths/~1pets/post/requestBody/content/application~1json/examples/bad/value',
            '/paths/~1pets/post/responses/200/content/application~1json/examples/bad/value',
        ], array_column($report['issues'], 'pointer'));

        OpenApiSpecLoader::configure($this->workDir);
        foreach ([[$good, true], [$bad, false]] as [$value, $valid]) {
            $body = DecodedBody::fromJsonValue($value);
            $request = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'POST', '/pets', [], [], $body, 'application/json');
            $response = (new OpenApiResponseValidator())->validateWithoutRecording('parity', 'POST', '/pets', 200, $body, 'application/json');
            foreach ([$request, $response] as $result) {
                $this->assertSame($valid, $result->isValid(), $result->errorMessage());
                if (!$valid) {
                    $this->assertSame($keyword, $result->issues()[0]->keyword);
                }
            }
        }
    }

    #[Test]
    public function nested_referenced_counts_generate_the_same_cases_for_each_integer_spelling(): void
    {
        $expected = null;
        foreach (['integer' => '2', 'decimal' => '2.0', 'exponent' => '2e0'] as $name => $bound) {
            $this->writeSpec($name . '-child.json', sprintf('{"$schema":"http://json-schema.org/draft-07/schema#","type":"string","minLength":%s,"maxLength":%s}', $bound, $bound));
            $schema = ['type' => 'object', 'properties' => ['maxLength' => ['$ref' => './' . $name . '-child.json']], 'required' => ['maxLength']];
            $content = ['application/json' => ['schema' => $schema]];
            $spec = $this->operationSpec([
                'requestBody' => ['required' => true, 'content' => $content],
                'responses' => ['200' => ['description' => 'ok', 'content' => $content]],
            ], '3.2.1', 'post');
            $report = $this->runJsonDoctor($this->writeSpec($name . '.json', json_encode($spec, JSON_THROW_ON_ERROR)), $exit);
            $this->assertSame(DoctorCommand::EXIT_OK, $exit, json_encode($report['issues'], JSON_THROW_ON_ERROR));
            OpenApiSpecLoader::configure($this->workDir);
            $generated = [];
            foreach (OpenApiEndpointExplorer::explore($name, 'POST', '/pets', cases: 3, seed: 42) as $case) {
                $generated[] = $case->body;
                $this->assertTrue((new OpenApiResponseValidator())->validateWithoutRecording($name, 'POST', '/pets', 200, DecodedBody::fromLegacy($case->body), 'application/json')->isValid());
            }
            $this->assertCount(3, $generated);
            $expected ??= $generated;
            $this->assertSame($expected, $generated);
            $this->assertFalse((new OpenApiRequestValidator())->validateWithoutRecording($name, 'POST', '/pets', [], [], DecodedBody::present(['maxLength' => 'foo']), 'application/json')->isValid());
        }
    }

    #[Test]
    public function ref_sibling_counts_generate_the_same_mutations_for_each_integer_spelling(): void
    {
        foreach (['integer' => '2', 'decimal' => '2.0', 'exponent' => '2e0'] as $name => $bound) {
            $schema = ['$ref' => '#/components/schemas/Base', 'maxLength' => 'COUNT'];
            $spec = $this->operationSpec([
                'requestBody' => ['content' => ['application/json' => ['schema' => $schema]]],
                'responses' => ['200' => ['description' => 'ok']],
            ], '3.1.0', 'post');
            $spec['components']['schemas']['Base'] = ['maxLength' => 5];
            $this->writeSpec($name . '.json', str_replace('"COUNT"', $bound, json_encode($spec, JSON_THROW_ON_ERROR)));
            OpenApiSpecLoader::configure($this->workDir);

            $generated = [];
            foreach (OpenApiEndpointExplorer::exploreInvalid($name, 'POST', '/pets', [4], cases: 3, seed: 42) as $case) {
                $generated[] = $case->body;
            }
            $this->assertSame(['xxx', 'xxx', 'xxx'], $generated);
        }
    }

    #[Test]
    public function draft_seven_ignores_counts_inside_prefix_items_during_exploration(): void
    {
        $schema = [
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => 1,
            'prefixItems' => [['type' => 'string', 'minLength' => 2.0, 'maxLength' => 2.0]],
            'items' => ['type' => 'integer'],
        ];
        $spec = $this->operationSpec([
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]],
            'responses' => ['200' => ['description' => 'ok']],
        ], '3.1.0', 'post');
        $spec['jsonSchemaDialect'] = 'http://json-schema.org/draft-07/schema#';
        $this->writeSpec('tuple.json', json_encode($spec, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        OpenApiSpecLoader::configure($this->workDir);

        foreach (OpenApiEndpointExplorer::explore('tuple', 'POST', '/pets', cases: 3, seed: 42) as $case) {
            $this->assertIsInt($case->body[0]);
        }
    }

    #[Test]
    public function json_counts_retain_the_exact_integer_before_float_rounding(): void
    {
        foreach (['e0', '.0', '0e-1'] as $index => $suffix) {
            $name = 'exact-' . $index;
            $bound = PHP_INT_MAX . $suffix;
            $json = sprintf('{"openapi":"3.1.0","info":{"title":"Counts","version":"1"},"paths":{"/pets":{"get":{"responses":{"200":{"description":"ok","content":{"application/json":{"schema":{"type":"string","maxLength":%s}}}}}}}}}', $bound);
            $report = $this->runJsonDoctor($this->writeSpec($name . '.json', $json), $exit);
            $this->assertSame(DoctorCommand::EXIT_OK, $exit, json_encode($report['issues'], JSON_THROW_ON_ERROR));
            OpenApiSpecLoader::configure($this->workDir);
            $result = (new OpenApiResponseValidator())->validateWithoutRecording($name, 'GET', '/pets', 200, DecodedBody::present('f'), 'application/json');
            $this->assertTrue($result->isValid(), $bound);
        }
    }

    #[Test]
    public function invalid_counts_are_not_truncated_or_coerced(): void
    {
        foreach (['2.5', '-2.0', '"2"', '1e100', '1e400', '2.0000000000000001', '-1e-400', '1e-400', '1.9e-9999999999999999999999', '9223372036854775808.0'] as $index => $bound) {
            $name = 'bad-' . $index;
            $json = sprintf('{"openapi":"3.1.0","info":{"title":"Counts","version":"1"},"paths":{"/pets":{"get":{"responses":{"200":{"description":"ok","content":{"application/json":{"schema":{"type":"string","maxLength":%s}}}}}}}}}', $bound);
            $report = $this->runJsonDoctor($this->writeSpec($name . '.json', $json), $exit);
            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, $bound);
            $this->assertContains('GSO306', array_column($report['issues'], 'code'), $bound);
            OpenApiSpecLoader::configure($this->workDir);
            $result = (new OpenApiResponseValidator())->validateWithoutRecording($name, 'GET', '/pets', 200, DecodedBody::present('f'), 'application/json');
            $this->assertFalse($result->isValid(), $bound);
        }
    }

    #[Test]
    public function examples_that_match_their_schema_raise_no_issue(): void
    {
        // Includes a 3.0 `nullable` example, an empty-object example, and a
        // Schema-level example carrying both readOnly and writeOnly properties,
        // its own and those of the subtype a discriminator mapping names.
        $report = $this->runJsonDoctor(__DIR__ . '/../../fixtures/specs/example-drift-valid.json', $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);
    }

    #[Test]
    public function examples_that_do_not_match_their_schema_are_warnings_with_their_pointer(): void
    {
        $report = $this->runJsonDoctor(__DIR__ . '/../../fixtures/specs/example-drift-3.0.json', $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $examples = array_values(array_filter($report['issues'], static fn(array $issue): bool => $issue['category'] === 'example'));
        $this->assertSame([
            '/components/schemas/Pet/properties/age/example' => '/minimum',
            '/paths/~1pets~1{id}/parameters/0/example' => '/type',
            '/paths/~1pets~1{id}/put/requestBody/content/application~1json/example' => '/properties',
            '/paths/~1pets~1{id}/post/parameters/0/examples/tooBig/value' => '/maximum',
            '/paths/~1pets~1{id}/post/requestBody/content/application~1json/example' => '/properties/name/type',
            '/paths/~1pets~1{id}/post/responses/200/headers/X-Rate-Limit/example' => '/type',
            '/paths/~1pets~1{id}/post/responses/200/content/application~1json/examples/missingName/value' => '/required',
        ], array_column($examples, 'schema_pointer', 'pointer'));
        foreach ($examples as $issue) {
            $this->assertSame('warning', $issue['severity']);
            $this->assertSame('GSO314', $issue['code']);
        }
    }

    #[Test]
    public function schema_examples_arrays_are_checked_on_openapi_3_1(): void
    {
        $report = $this->runJsonDoctor(__DIR__ . '/../../fixtures/specs/example-drift-3.1.json', $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame(
            ['/paths/~1pets/get/responses/200/content/application~1json/schema/examples/1' => '/items/properties/id/type'],
            array_column($report['issues'], 'schema_pointer', 'pointer'),
        );
    }

    #[Test]
    public function schema_examples_holding_empty_objects_keep_their_json_types(): void
    {
        // Schema-level examples lose `{}` to `[]` in the loaded spec.
        $schema = <<<'JSON'
            {"type": "object", "properties": {
              "nested": {"type": "object", "required": ["child"], "properties": {"child": {"type": "object"}}, "example": {"child": {}}},
              "listed": {"type": "array", "items": {"type": "object"}, "example": [{}, {"a": {}}]},
              "examples": {"type": "array", "items": {"type": "object"}, "examples": [[{}]]},
              "wrong": {"type": "object", "properties": {"child": {"type": "object"}}, "example": {"child": "x"}},
              "wrongListed": {"type": "array", "items": {"type": "object"}, "example": [{}, 1]},
              "emptyList": {"type": "object", "example": []},
              "arrayOrObject": {"type": ["array", "object"], "minProperties": 1, "example": []},
              "constObject": {"const": {}, "example": {}},
              "enumObject": {"enum": [{}, {"a": {}}], "examples": [{}, {"a": {}}]},
              "external": {"$ref": "empty-object-external.json"},
              "externalEmptyList": {"$ref": "empty-object-external-wrong.json"}
            }}
            JSON;
        $this->writeSpec('empty-object-external.json', '{"type": "object", "properties": {"child": {"type": "object"}}, "example": {"child": {}}}');
        $this->writeSpec('empty-object-external-wrong.json', '{"type": "object", "example": []}');
        $spec = $this->writeSpec('empty-object-examples.json', <<<JSON
            {"openapi": "3.1.0", "info": {"title": "t", "version": "1"}, "paths": {"/pets": {"get": {"responses": {"200": {
              "description": "ok", "content": {"application/json": {"schema": {$schema}}}
            }}}}}}
            JSON);

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $prefix = '/paths/~1pets/get/responses/200/content/application~1json/schema/properties';
        $this->assertSame([
            $prefix . '/wrong/example' => '/properties/child/type',
            $prefix . '/wrongListed/example' => '/items/type',
            $prefix . '/emptyList/example' => '/type',
            $prefix . '/externalEmptyList/example' => '/type',
        ], array_column($report['issues'], 'schema_pointer', 'pointer'));
    }

    #[Test]
    public function an_empty_encoding_for_a_part_named_like_a_declared_value_is_well_formed(): void
    {
        $spec = $this->writeSpec('encoding-part-names.json', <<<'JSON'
            {"openapi": "3.1.0", "info": {"title": "t", "version": "1"}, "paths": {"/upload": {"post": {
              "requestBody": {"content": {"multipart/form-data": {
                "schema": {"type": "object", "properties": {"example": {"type": "string"}, "const": {"type": "string"}}},
                "encoding": {"example": {}, "const": {}}
              }}},
              "responses": {"204": {"description": "ok"}}
            }}}}
            JSON);

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);
    }

    #[Test]
    public function an_openapi_3_0_ref_checks_the_example_of_its_target_not_its_ignored_sibling(): void
    {
        $spec = $this->writeSpec('ref-sibling-example.json', <<<'JSON'
            {"openapi": "3.0.3", "info": {"title": "t", "version": "1"}, "paths": {"/pets": {"get": {"responses": {"200": {
              "description": "ok", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/Count", "example": "x"}}}
            }}}}},
            "components": {"schemas": {"Count": {"type": "integer", "example": 1}}}}
            JSON);

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);
    }

    #[Test]
    public function an_example_that_leaves_out_a_required_property_with_a_default_is_reported(): void
    {
        // Issue #921: doctor reads `required` as runtime validation does.
        $spec = $this->writeSpec('required-default-example.json', <<<'JSON'
            {"openapi": "3.1.0", "info": {"title": "t", "version": "1"}, "paths": {"/p": {"get": {"responses": {"200": {
              "description": "ok", "content": {"application/json": {
                "schema": {"type": "object", "required": ["a"], "properties": {"a": {"type": "string", "default": "x"}}},
                "example": {}
              }}
            }}}}}}
            JSON);

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertCount(1, $report['issues']);
        $this->assertSame('GSO314', $report['issues'][0]['code']);
    }

    #[Test]
    public function an_example_is_not_cast_by_an_opis_pragma(): void
    {
        // Issue #938: doctor reads opis extension keywords as runtime validation does.
        $spec = $this->writeSpec('pragma-example.json', <<<'JSON'
            {"openapi": "3.1.0", "info": {"title": "t", "version": "1"}, "paths": {"/p": {"get": {"responses": {"200": {
              "description": "ok", "content": {"application/json": {
                "schema": {"type": "integer", "$pragma": {"cast": "integer"}},
                "example": "5"
              }}
            }}}}}}
            JSON);

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertCount(1, $report['issues']);
        $this->assertSame('GSO314', $report['issues'][0]['code']);
    }

    /**
     * Issue #938: a schema opis cannot parse fails every body that reaches it,
     * so doctor reports it whether or not an example reaches it.
     *
     * @param array<string, mixed> $schema
     */
    #[Test]
    #[DataProvider('provideA_schema_opis_cannot_parse_is_a_structure_error_in_doctor_and_runtimeCases')]
    public function a_schema_opis_cannot_parse_is_a_structure_error_in_doctor_and_runtime(string $openapi, array $schema): void
    {
        $body = isset($schema['properties']) ? ['n' => 1] : 6;
        foreach ([null, $body] as $example) {
            $media = ['schema' => $schema] + ($example === null ? [] : ['example' => $example]);
            $spec = $this->operationSpec(['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => $media]]]], $openapi);
            $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

            $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit, (string) json_encode($report['issues']));
            $this->assertSame([['error', 'structure']], array_map(static fn(array $issue): array => [$issue['severity'], $issue['category']], $report['issues']));
            $this->assertStringContainsString('/paths/~1pets/get/responses/200/content/application~1json/schema', $report['issues'][0]['message']);
        }

        OpenApiSpecLoader::configure($this->workDir);
        $result = (new OpenApiResponseValidator())->validateWithoutRecording('parity', 'GET', '/pets', 200, DecodedBody::fromLegacy($body), 'application/json');
        $this->assertFalse($result->isValid());
    }

    #[Test]
    public function a_schema_opis_cannot_parse_is_reported_once_however_often_it_is_referenced(): void
    {
        $json = ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Bound']]]];
        $spec = $this->operationSpec(['responses' => ['200' => ['description' => 'ok'] + $json, '201' => ['description' => 'ok'] + $json]]);
        $spec['components'] = ['schemas' => ['Bound' => ['type' => 'integer', 'exclusiveMinimum' => true]]];
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame([['error', 'structure']], array_map(static fn(array $issue): array => [$issue['severity'], $issue['category']], $report['issues']));
    }

    /**
     * Issue #938: doctor follows only the subschemas opis reads, so it never
     * reports a schema error runtime validation does not hit.
     *
     * @param array<string, mixed> $schema
     */
    #[Test]
    #[DataProvider('provideA_subschema_opis_never_reads_is_clean_in_doctor_and_runtimeCases')]
    public function a_subschema_opis_never_reads_is_clean_in_doctor_and_runtime(string $openapi, array $schema, mixed $body): void
    {
        $spec = $this->operationSpec(['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema]]]]], $openapi);
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit, (string) json_encode($report['issues']));
        $this->assertNotContains('error', array_column($report['issues'], 'severity'));

        OpenApiSpecLoader::configure($this->workDir);
        // The converter warns once about a keyword the OAS version does not define.
        set_error_handler(static fn(): bool => true, E_USER_WARNING);

        try {
            $result = (new OpenApiResponseValidator())->validateWithoutRecording('parity', 'GET', '/pets', 200, DecodedBody::fromLegacy($body), 'application/json');
        } finally {
            restore_error_handler();
        }
        $this->assertTrue($result->isValid(), $result->errorMessage());
    }

    /**
     * Issue #938: opis also rejects a repeated `$id` anywhere in the schema,
     * data included, and a bound JSON writes as `1e999`.
     */
    #[Test]
    #[DataProvider('provideA_schema_opis_rejects_while_loading_is_a_structure_error_in_doctor_and_runtimeCases')]
    public function a_schema_opis_rejects_while_loading_is_a_structure_error_in_doctor_and_runtime(string $openapi, string $schema, string $components): void
    {
        $spec = $this->writeSpec('parity.json', sprintf(
            '{"openapi":"%s","info":{"title":"t","version":"1"},"paths":{"/pets":{"get":{"responses":{"200":{"description":"ok","content":{"application/json":{"schema":%s}}}}}}},"components":{"schemas":%s}}',
            $openapi,
            $schema,
            $components,
        ));
        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_DIAGNOSTIC_FAILURE, $exit);
        $this->assertSame([['error', 'structure']], array_map(static fn(array $issue): array => [$issue['severity'], $issue['category']], $report['issues']));

        OpenApiSpecLoader::configure($this->workDir);
        $this->assertFalse((new OpenApiResponseValidator())->validateWithoutRecording('parity', 'GET', '/pets', 200, DecodedBody::present(['a' => ['k' => 1], 'price' => 1]), 'application/json')->isValid());
    }

    #[Test]
    #[DataProvider('provideOpenapi_32_dialects_apply_to_requests_and_responsesCases')]
    public function openapi_32_dialects_apply_to_requests_and_responses(?string $document, ?string $resource): void
    {
        $schema = ['type' => 'array', 'prefixItems' => [['type' => 'integer']]];
        if ($resource !== null) {
            $schema['$schema'] = $resource;
        }
        $content = ['application/json' => ['schema' => $schema, 'examples' => [
            'good' => ['value' => [5]],
            'bad' => ['value' => ['x']],
        ]]];
        $spec = $this->operationSpec([
            'requestBody' => ['required' => true, 'content' => $content],
            'responses' => ['200' => ['description' => 'ok', 'content' => $content]],
        ], '3.2.1', 'post');
        if ($document !== null) {
            $spec['jsonSchemaDialect'] = $document;
        }
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', json_encode($spec, JSON_THROW_ON_ERROR)), $exit);
        $this->assertSame(DoctorCommand::EXIT_OK, $exit, json_encode($report['issues'], JSON_THROW_ON_ERROR));
        $this->assertSame([
            '/paths/~1pets/post/requestBody/content/application~1json/examples/bad/value',
            '/paths/~1pets/post/responses/200/content/application~1json/examples/bad/value',
        ], array_column($report['issues'], 'pointer'));
        OpenApiSpecLoader::configure($this->workDir);
        foreach ([[[5], true], [['x'], false]] as [$body, $valid]) {
            $request = (new OpenApiRequestValidator())->validateWithoutRecording('parity', 'POST', '/pets', [], [], DecodedBody::fromLegacy($body), 'application/json');
            $response = (new OpenApiResponseValidator())->validateWithoutRecording('parity', 'POST', '/pets', 200, DecodedBody::fromLegacy($body), 'application/json');
            $this->assertSame($valid, $request->isValid(), $request->errorMessage());
            $this->assertSame($valid, $response->isValid(), $response->errorMessage());
        }
    }

    #[Test]
    public function child_examples_inherit_a_resource_dialect_until_their_own_override(): void
    {
        $tuple = ['type' => 'array', 'prefixItems' => [['type' => 'integer']], 'examples' => [[5], ['x']]];
        $draft = 'http://json-schema.org/draft-07/schema#';
        $spec = $this->responseSpec(['application/json' => ['schema' => [
            '$schema' => 'https://spec.openapis.org/oas/3.2/dialect/2026-02-26',
            'properties' => ['child' => $tuple, 'override' => ['$schema' => $draft] + $tuple],
        ]]], '3.2.1');
        $spec['jsonSchemaDialect'] = $draft;
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', json_encode($spec, JSON_THROW_ON_ERROR)), $exit);
        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([
            '/paths/~1pets/get/responses/200/content/application~1json/schema/properties/child/examples/1',
        ], array_column($report['issues'], 'pointer'));

        OpenApiSpecLoader::configure($this->workDir);
        $this->assertFalse((new OpenApiResponseValidator())->validateWithoutRecording('parity', 'GET', '/pets', 200, DecodedBody::present(['child' => ['x']]), 'application/json')->isValid());
    }

    #[Test]
    public function published_external_dialects_retain_ref_siblings_and_reject_unknown_dates(): void
    {
        $this->writeSpec('tuple.json', '{"$schema":"https://spec.openapis.org/oas/3.2/dialect/2025-09-17","type":"array","prefixItems":[{"type":"integer"}]}');
        $spec = $this->responseSpec(['application/json' => [
            'schema' => ['$ref' => './tuple.json', 'minItems' => 1],
            'examples' => ['good' => ['value' => [5]], 'bad' => ['value' => ['x']], 'empty' => ['value' => []]],
        ]], '3.2.1');
        $spec['jsonSchemaDialect'] = 'https://spec.openapis.org/oas/3.2/dialect/2026-02-26';
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', json_encode($spec, JSON_THROW_ON_ERROR)), $exit);
        $this->assertSame(DoctorCommand::EXIT_OK, $exit, json_encode($report['issues'], JSON_THROW_ON_ERROR));

        $this->assertSame([
            '/paths/~1pets/get/responses/200/content/application~1json/examples/bad/value',
            '/paths/~1pets/get/responses/200/content/application~1json/examples/empty/value',
        ], array_column($report['issues'], 'pointer'));
        OpenApiSpecLoader::configure($this->workDir);
        $validator = new OpenApiResponseValidator();
        foreach ([[[5], true], [['x'], false], [[], false]] as [$body, $valid]) {
            $result = $validator->validateWithoutRecording('parity', 'GET', '/pets', 200, DecodedBody::fromLegacy($body), 'application/json');
            $this->assertSame($valid, $result->isValid(), $result->errorMessage());
        }

        $spec['jsonSchemaDialect'] = 'https://spec.openapis.org/oas/3.2/dialect/2999-01-01';
        $report = $this->runJsonDoctor($this->writeSpec('unknown.json', json_encode($spec, JSON_THROW_ON_ERROR)), $exit);
        $this->assertNotSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertStringContainsString('GSO304', json_encode($report['issues'], JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function an_openapi_3_0_boolean_exclusive_bound_is_clean_in_doctor_and_runtime(): void
    {
        $schema = ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true];
        foreach ([[], ['example' => 6]] as $example) {
            $spec = $this->operationSpec(['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema] + $example]]]], '3.0.3');
            $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

            $this->assertSame(DoctorCommand::EXIT_OK, $exit);
            $this->assertSame([], $report['issues']);
        }

        OpenApiSpecLoader::configure($this->workDir);
        $this->assertTrue((new OpenApiResponseValidator())->validateWithoutRecording('parity', 'GET', '/pets', 200, DecodedBody::present(6), 'application/json')->isValid());
        $this->assertFalse((new OpenApiResponseValidator())->validateWithoutRecording('parity', 'GET', '/pets', 200, DecodedBody::present(5), 'application/json')->isValid());
    }

    #[Test]
    public function an_enum_component_no_operation_references_is_one_warning_in_json_and_text(): void
    {
        $spec = __DIR__ . '/../../fixtures/specs/unreferenced-enum.json';
        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame('warning', $report['status']);
        $this->assertCount(1, $report['issues']);
        $this->assertSame('warning', $report['issues'][0]['severity']);
        $this->assertSame('enum', $report['issues'][0]['category']);
        $this->assertSame('GSO315', $report['issues'][0]['code']);
        $this->assertSame('/components/schemas/LegacyPetStatus', $report['issues'][0]['pointer']);

        [$exit, $text] = $this->runDoctor(['specs' => [$spec]]);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame(1, substr_count($text, 'WARNING [GSO315] [enum]'));
        $this->assertStringContainsString('`LegacyPetStatus`', $text);
    }

    #[Test]
    public function enum_components_count_as_referenced_only_through_a_ref_an_operation_reaches(): void
    {
        $enum = ['type' => 'string', 'enum' => ['a']];
        $json = static fn(string $ref): array => ['content' => ['application/json' => ['schema' => ['$ref' => $ref]]]];
        $this->writeSpec('alias-target.json', (string) json_encode($enum, JSON_THROW_ON_ERROR));
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => [
                '/a' => ['post' => [
                    'requestBody' => $json('#/components/schemas/Body'),
                    'callbacks' => ['done' => ['{$request.body#/url}' => ['post' => [
                        'requestBody' => $json('#/components/schemas/ViaCallback'),
                        'responses' => ['204' => ['description' => 'ok']],
                    ]]]],
                    'responses' => ['200' => ['description' => 'ok'] + $json('./alias-target.json')],
                ]],
            ],
            'webhooks' => ['ping' => ['post' => ['requestBody' => $json('#/components/schemas/ViaWebhook')]]],
            'components' => ['schemas' => [
                // `default` here is a property name, not the opaque keyword.
                'Body' => ['type' => 'object', 'properties' => [
                    'default' => ['$ref' => '#/components/schemas/a~1b'],
                ], 'example' => ['$ref' => '#/components/schemas/InExample']],
                'a/b' => $enum,
                'ViaCallback' => $enum,
                'ViaWebhook' => $enum,
                'Alias' => ['$ref' => './alias-target.json'],
                'Dead' => ['type' => 'object', 'properties' => ['s' => ['$ref' => '#/components/schemas/OnlyFromDead']]],
                'OnlyFromDead' => $enum,
                'InExample' => $enum,
            ]],
        ];
        $report = $this->runJsonDoctor($this->writeSpec('reach.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame(
            ['/components/schemas/OnlyFromDead', '/components/schemas/InExample'],
            array_column(array_filter($report['issues'], static fn(array $issue): bool => $issue['category'] === 'enum'), 'pointer'),
        );
    }

    /** Dereferencing replaces every `$ref` with a copy of its target (#1173). */
    /** The value of an extension is data (issue #1212): the scan for unused enums does not follow it either. */
    #[Test]
    public function a_ref_inside_an_extension_is_not_a_reference(): void
    {
        $spec = $this->writeSpec('extension.json', (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => [
                'x-code' => ['$ref' => '#/nope'],
                'x-sample' => ['$ref' => './missing.json'],
                'responses' => [
                    'x-debug' => ['$ref' => './missing.json'],
                    'default' => ['description' => 'OK', 'content' => ['x-world/x-scene+json' => ['schema' => ['$ref' => '#/components/schemas/Status']]]],
                ],
            ]]],
            'webhooks' => ['x-event' => ['post' => ['responses' => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Kind']]]]]]]],
            'components' => ['schemas' => ['Status' => ['type' => 'string', 'enum' => ['a', 'b']], 'Kind' => ['type' => 'string', 'enum' => ['c']]]],
        ], JSON_THROW_ON_ERROR));

        $report = $this->runJsonDoctor($spec, $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame([], $report['issues']);
    }

    #[Test]
    public function an_enum_component_an_operation_holds_a_copy_of_counts_as_referenced(): void
    {
        $used = ['type' => 'string', 'enum' => ['a']];
        $copied = ['type' => 'string', 'description' => 'Copied', 'enum' => ['b']];
        $json = static fn(array $schema): array => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema]]];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/a' => ['get' => ['responses' => [
                '200' => $json(['type' => 'object', 'properties' => ['s' => $copied]]),
                '400' => $json(['$ref' => '#/components/schemas/Used']),
            ]]]],
            'components' => ['schemas' => [
                'Copied' => $copied,
                'Used' => $used,
                // The same definition as `Used`, which only a `$ref` reaches.
                'Twin' => $used,
                'SameValues' => ['type' => 'string', 'enum' => ['b']],
            ]],
        ];
        $report = $this->runJsonDoctor($this->writeSpec('copies.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame(['/components/schemas/Twin', '/components/schemas/SameValues'], array_column($report['issues'], 'pointer'));
    }

    #[Test]
    public function a_base_path_without_names_lists_documents(): void
    {
        $config = tempnam(sys_get_temp_dir(), 'gesso-config-');
        $specs = __DIR__ . '/../../fixtures/specs';
        file_put_contents($config, "<?php return ['spec' => ['base_path' => '{$specs}']];");
        $stderr = '';
        $command = new DoctorCommand(
            stdoutWriter: static fn(string $msg): null => null,
            stderrWriter: static function (string $msg) use (&$stderr): void {
                $stderr .= $msg;
            },
        );

        $exit = $command->run(['config' => $config]);
        unlink($config);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString(
            'At least one --spec is required, or set spec.default in gesso.php. Documents in ' . realpath($specs) . ': ',
            $stderr,
        );
    }

    /**
     * Write `$spec` as the `parity` spec, run the doctor, and assert it adds
     * only exit-0 `skipped/feature` issues whose first message names every
     * fragment. The runtime loader is left pointing at the same spec.
     *
     * @param array<string, mixed> $spec
     * @param list<string> $fragments
     *
     * @return list<string> the skipped messages
     */
    private function assertSkippedFeature(array $spec, array $fragments, int $count = 1): array
    {
        $report = $this->runJsonDoctor($this->writeSpec('parity.json', (string) json_encode($spec, JSON_THROW_ON_ERROR)), $exit);

        $this->assertSame(DoctorCommand::EXIT_OK, $exit);
        $this->assertSame('warning', $report['status']);
        $this->assertSame($count, $report['summary']['skipped']);
        $this->assertSame([['skipped', 'feature']], array_values(array_unique(array_map(
            static fn(array $issue): array => [$issue['severity'], $issue['category']],
            $report['issues'],
        ), SORT_REGULAR)));
        $messages = array_column($report['issues'], 'message');
        foreach ($fragments as $fragment) {
            $this->assertStringContainsString($fragment, $messages[0]);
        }
        OpenApiSpecLoader::configure($this->workDir);

        return $messages;
    }

    /**
     * @param array<string, mixed> $operation
     * @param list<array<string, mixed>> $pathParameters
     *
     * @return array<string, mixed>
     */
    private function operationSpec(array $operation, string $openapi = '3.1.0', string $method = 'get', array $pathParameters = []): array
    {
        $operation += ['responses' => ['200' => ['description' => 'ok']]];
        $pathItem = [$method => $operation];
        if ($pathParameters !== []) {
            $pathItem['parameters'] = $pathParameters;
        }

        return [
            'openapi' => $openapi,
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => $pathItem],
        ];
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed>
     */
    private function responseSpec(array $content, string $openapi = '3.1.0'): array
    {
        return $this->operationSpec(['responses' => ['200' => ['description' => 'ok', 'content' => $content]]], $openapi);
    }

    private function runtimeResponse(string $body, string $contentType): OpenApiValidationResult
    {
        return (new OpenApiResponseValidator(new StrictRequiredTracker()))->validateWithoutRecording('parity', 'GET', '/pets', 200, DecodedBody::fromLegacy($body), $contentType);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, string, string}
     */
    private function runDoctor(array $options): array
    {
        $stdout = '';
        $stderr = '';
        $command = new DoctorCommand(
            stdoutWriter: static function (string $message) use (&$stdout): void {
                $stdout .= $message;
            },
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
        );
        /** @phpstan-ignore argument.type */
        $exit = $command->run($options);

        return [$exit, $stdout, $stderr];
    }

    private function writeSpec(string $name, string $contents): string
    {
        $path = $this->workDir . '/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }

    private function validSpec(string $path): string
    {
        return (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => [$path => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]],
        ], JSON_THROW_ON_ERROR);
    }

    private function basicAuthSpec(string $path): string
    {
        return (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => [$path => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]],
            'components' => ['securitySchemes' => ['ClientBasicAuth' => ['type' => 'http', 'scheme' => 'basic']]],
        ], JSON_THROW_ON_ERROR);
    }

    private function specWithResponse(mixed $response): string
    {
        return (string) json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1'],
            'paths' => ['/pets' => ['get' => ['responses' => ['200' => $response]]]],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param-out int $exit
     *
     * @return array<string, mixed>
     */
    private function runJsonDoctor(string $spec, ?int &$exit): array
    {
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });
        $exit = $command->run(['specs' => [$spec], 'format' => 'json']);

        return self::assertMatchesPublishedSchema('doctor', $output);
    }
}
