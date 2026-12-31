<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\BaselineDiffCommand;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Cli\StubsCommand;
use Studio\Gesso\Coverage\CoverageMergeCommand;

use function array_filter;
use function array_values;
use function dirname;
use function escapeshellarg;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function is_resource;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_open;
use function realpath;
use function sprintf;
use function stream_get_contents;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function uniqid;
use function unlink;

final class GessoCliIntegrationTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2);
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function provideRoot_help_lists_the_v2_gesso_commandsCases(): iterable
    {
        yield 'no arguments' => [[]];
        yield 'list' => [['list']];
        yield 'long help' => [['--help']];
        yield 'short help' => [['-h']];
    }

    /** @return iterable<string, array{string}> */
    public static function provideEvery_subcommand_help_lists_the_shared_output_flags_and_exit_codesCases(): iterable
    {
        foreach (['doctor', 'coverage:merge', 'coverage:gate', 'baseline:diff', 'stubs', 'explain', 'fuzz:export', 'phpstan:aliases'] as $command) {
            yield $command => [$command];
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function provideBaseline_diff_fails_on_an_added_entry_and_passes_on_a_removed_oneCases(): iterable
    {
        yield 'violations' => [
            'baseline_version',
            'violations',
            '{"spec":"front","method":"GET","path":"/pets","category":"response.body","keyword":"type"}',
        ];
        yield 'coverage' => [
            'coverage_baseline_version',
            'uncovered_responses',
            '{"spec":"front","method":"GET","path":"/pets","status":"200","content_type":"application/json"}',
        ];
    }

    /** @param list<string> $arguments */
    #[Test]
    #[DataProvider('provideRoot_help_lists_the_v2_gesso_commandsCases')]
    public function root_help_lists_the_v2_gesso_commands(array $arguments): void
    {
        [$exit, $stdout, $stderr] = $this->runCli($arguments);

        $this->assertSame(0, $exit);
        $this->assertSame('', $stderr);
        $this->assertSame(
            file_get_contents($this->repoRoot . '/tests/fixtures/compatibility/v3-gesso-help.txt'),
            $stdout,
        );
        // New commands and global options are additive, so every earlier help
        // line must survive them — containment against the frozen captures.
        foreach (['v1.10-gesso-help.txt', 'v2-gesso-help.txt'] as $capture) {
            foreach (explode("\n", (string) file_get_contents($this->repoRoot . '/tests/fixtures/compatibility/' . $capture)) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $this->assertStringContainsString($line, $stdout, $capture . ' help line must be retained');
            }
        }
    }

    #[Test]
    public function version_prints_the_installed_version_and_exits_zero(): void
    {
        [$exit, $stdout, $stderr] = $this->runCli(['--version']);

        $this->assertSame(0, $exit);
        $this->assertSame('', $stderr);
        $this->assertMatchesRegularExpression('/^gesso \S+\n$/', $stdout);
    }

    #[Test]
    public function composer_proxy_autoloader_takes_precedence_over_the_repository_vendor(): void
    {
        $process = proc_open([
            PHP_BINARY,
            '-r',
            '$GLOBALS["_composer_autoload_path"] = $argv[1]; require $argv[2];',
            $this->repoRoot . '/tests/fixtures/cli/consumer-autoload.php',
            $this->repoRoot . '/bin/gesso',
        ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoRoot);
        $this->assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        $this->assertSame(23, proc_close($process));
        $this->assertSame("consumer autoloader selected\n", $stdout);
        $this->assertSame('', $stderr);
    }

    #[Test]
    public function help_documents_the_version_flag(): void
    {
        [, $stdout] = $this->runCli(['--help']);

        $this->assertStringContainsString('Global options:', $stdout);
        $this->assertStringContainsString('--version', $stdout);
    }

    #[Test]
    public function doctor_uses_the_gesso_invocation_in_help_and_usage_errors(): void
    {
        [$helpExit, $helpStdout, $helpStderr] = $this->runCli(['doctor', '--help']);
        [$errorExit, $errorStdout, $errorStderr] = $this->runCli(['doctor']);

        $this->assertSame(0, $helpExit);
        $this->assertSame('', $helpStderr);
        $this->assertSame(
            file_get_contents($this->repoRoot . '/tests/fixtures/compatibility/v2-gesso-doctor-help.txt'),
            $helpStdout,
        );
        $this->assertSame(2, $errorExit);
        $this->assertSame('', $errorStdout);
        $this->assertSame(
            file_get_contents($this->repoRoot . '/tests/fixtures/compatibility/v2-gesso-doctor-usage-error.txt'),
            $errorStderr,
        );
    }

    #[Test]
    public function doctor_keeps_repeated_references_shared_under_a_memory_limit(): void
    {
        $fields = $paths = [];
        for ($i = 0; $i < 300; $i++) {
            $fields["field{$i}"] = ['type' => 'string'];
            $paths["/item{$i}"] = ['get' => ['responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Item']]],
            ]]]];
        }
        $spec = sys_get_temp_dir() . '/gesso-shared-' . uniqid('', true) . '.json';
        file_put_contents($spec, json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'shared', 'version' => '1'],
            'paths' => $paths,
            'components' => ['schemas' => ['Item' => ['type' => 'object', 'properties' => $fields]]],
        ], JSON_THROW_ON_ERROR));

        try {
            // Copying all 300 × 300 fields during a read-only scan takes over 32M.
            [$exit, $stdout, $stderr] = $this->runCli(['doctor', '--format=json', '--spec=' . $spec], ['memory_limit=32M']);
            $this->assertSame(0, $exit, $stderr);
            $report = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(300, $report['summary']['responses']);
        } finally {
            unlink($spec);
        }
    }

    #[Test]
    public function coverage_merge_uses_the_gesso_invocation_in_help_and_usage_errors(): void
    {
        [$helpExit, $helpStdout, $helpStderr] = $this->runCli(['coverage:merge', '--help']);
        [$errorExit, $errorStdout, $errorStderr] = $this->runCli([
            'coverage:merge',
            '--spec-name=petstore-3.0',
        ]);

        $this->assertSame(0, $helpExit);
        $this->assertSame('', $helpStderr);
        // The subcommand must route --help to the canonical usage text under
        // the `gesso coverage:merge` invocation …
        $this->assertSame(CoverageMergeCommand::usage(), $helpStdout);
        // … and every v3.0 help line must survive per the v3.x CLI
        // compatibility policy. New flags may be appended, so this is
        // containment, not equality, against the frozen capture.
        $v3Help = (string) file_get_contents($this->repoRoot . '/tests/fixtures/compatibility/v3-gesso-coverage-merge-help.txt');
        foreach (explode("\n", $v3Help) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $this->assertStringContainsString($line, $helpStdout, 'v3 help line must be retained');
        }
        $this->assertSame(2, $errorExit);
        $this->assertSame('', $errorStdout);
        $this->assertSame(
            (string) file_get_contents($this->repoRoot . '/tests/fixtures/compatibility/v3-gesso-coverage-merge-usage-error.txt'),
            $errorStderr,
        );
    }

    #[Test]
    public function coverage_gate_uses_the_gesso_invocation_in_help_and_usage_errors(): void
    {
        [$helpExit, $helpStdout, $helpStderr] = $this->runCli(['coverage:gate', '--help']);
        [$errorExit, $errorStdout, $errorStderr] = $this->runCli(['coverage:gate', '--spec=openapi.json']);

        $this->assertSame(0, $helpExit);
        $this->assertSame('', $helpStderr);
        $this->assertSame(CoverageGateCommand::usage(), $helpStdout);
        $this->assertSame(2, $errorExit);
        $this->assertSame('', $errorStdout);
        $this->assertStringContainsString('[Gesso] --base-spec is required.', $errorStderr);
    }

    #[Test]
    public function baseline_diff_uses_the_gesso_invocation_in_help_and_usage_errors(): void
    {
        [$helpExit, $helpStdout, $helpStderr] = $this->runCli(['baseline:diff', '--help']);
        [$errorExit, $errorStdout, $errorStderr] = $this->runCli(['baseline:diff', '--head=head.json']);

        $this->assertSame(0, $helpExit);
        $this->assertSame('', $helpStderr);
        $this->assertSame(BaselineDiffCommand::usage(), $helpStdout);
        $this->assertSame(2, $errorExit);
        $this->assertSame('', $errorStdout);
        $this->assertStringContainsString('[Gesso] --base is required.', $errorStderr);
    }

    #[Test]
    #[DataProvider('provideBaseline_diff_fails_on_an_added_entry_and_passes_on_a_removed_oneCases')]
    public function baseline_diff_fails_on_an_added_entry_and_passes_on_a_removed_one(string $versionKey, string $listKey, string $entry): void
    {
        $empty = (string) tempnam(sys_get_temp_dir(), 'gesso-baseline-');
        $one = (string) tempnam(sys_get_temp_dir(), 'gesso-baseline-');
        file_put_contents($empty, sprintf('{"%s":1,"%s":[]}', $versionKey, $listKey));
        file_put_contents($one, sprintf('{"%s":1,"%s":[%s]}', $versionKey, $listKey, $entry));

        try {
            [$addedExit, $addedStdout, $addedStderr] = $this->runCli(['baseline:diff', '--base=' . $empty, '--head=' . $one]);
            [$removedExit, $removedStdout] = $this->runCli(['baseline:diff', '--base=' . $one, '--head=' . $empty]);
        } finally {
            unlink($empty);
            unlink($one);
        }

        $this->assertSame(1, $addedExit);
        $this->assertSame('', $addedStderr);
        $this->assertStringContainsString('  + [front] GET /pets', $addedStdout);
        $this->assertStringContainsString('[GSO407]', $addedStdout);
        $this->assertSame(0, $removedExit);
        $this->assertStringContainsString('no entries added against the base (1 -> 0 entries, 1 removed).', $removedStdout);
    }

    #[Test]
    public function stubs_uses_the_gesso_invocation_in_help_and_usage_errors(): void
    {
        [$helpExit, $helpStdout, $helpStderr] = $this->runCli(['stubs', '--help']);
        [$errorExit, $errorStdout, $errorStderr] = $this->runCli(['stubs']);

        $this->assertSame(0, $helpExit);
        $this->assertSame('', $helpStderr);
        $this->assertSame(StubsCommand::usage(), $helpStdout);
        $this->assertSame(2, $errorExit);
        $this->assertSame('', $errorStdout);
        $this->assertStringContainsString('[Gesso] --spec is required.', $errorStderr);
    }

    #[Test]
    public function fuzz_export_bytes_do_not_depend_on_php_ini(): void
    {
        $spec = $this->repoRoot . '/tests/fixtures/specs/fuzz-export.json';
        $outputs = [];
        foreach ([[], ['-d', 'precision=5', '-d', 'serialize_precision=17', '-d', 'arg_separator.output=;']] as $ini) {
            $process = proc_open(
                [PHP_BINARY, ...$ini, $this->repoRoot . '/bin/gesso', 'fuzz:export', '--spec=' . $spec, '--cases=3'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $this->repoRoot,
            );
            $this->assertIsResource($process);
            $outputs[] = (string) stream_get_contents($pipes[1]);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $this->assertSame(0, proc_close($process));
        }

        $this->assertStringContainsString('ratio=0.123456789012', $outputs[0]);
        $this->assertStringContainsString('grant_type=client_credentials', $outputs[0]);
        $this->assertSame($outputs[0], $outputs[1]);
    }

    #[Test]
    public function fuzz_export_memory_does_not_grow_with_the_number_of_operations(): void
    {
        $spec = $this->writeFuzzSpec(300);
        $output = $spec . '.out';

        try {
            // Holding the 18,000 rows takes more than 32M.
            [$exit, $stdout, $stderr] = $this->runCli(['fuzz:export', '--spec=' . $spec, '--side=requests'], ['memory_limit=24M']);
            $this->assertSame(0, $exit, $stderr);
            $this->assertSame(18_000, substr_count($stdout, "\n            \"operation_id\": "));

            [$exit, , $stderr] = $this->runCli(['fuzz:export', '--spec=' . $spec, '--side=requests', '--output-file=' . $output], ['memory_limit=24M']);
            $this->assertSame(0, $exit, $stderr);
            $this->assertTrue($stdout === file_get_contents($output), 'The output file differs from stdout.');

            // A selection generates only the selected operation, under the same limit.
            [$exit, $selected, $stderr] = $this->runCli(['fuzz:export', '--spec=' . $spec, '--side=requests', '--operation-id=get299'], ['memory_limit=24M']);
            $this->assertSame(0, $exit, $stderr);
            $rows = json_decode($selected, true, 512, JSON_THROW_ON_ERROR)['requests'];
            $this->assertCount(60, $rows);
            $this->assertSame(
                array_values(array_filter(
                    json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['requests'],
                    static fn(array $row): bool => $row['operation_id'] === 'get299',
                )),
                $rows,
            );
        } finally {
            unlink($spec);
            @unlink($output);
        }
    }

    #[Test]
    public function fuzz_export_writes_nothing_when_the_temporary_directory_is_unusable(): void
    {
        $spec = $this->writeFuzzSpec(100);

        try {
            [$exit, $stdout, $stderr] = $this->runCli(['fuzz:export', '--spec=' . $spec, '--side=requests'], ['sys_temp_dir=/nonexistent/gesso']);
        } finally {
            unlink($spec);
        }

        $this->assertSame(2, $exit);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString('/nonexistent/gesso', $stderr);
    }

    #[Test]
    #[DataProvider('provideEvery_subcommand_help_lists_the_shared_output_flags_and_exit_codesCases')]
    public function every_subcommand_help_lists_the_shared_output_flags_and_exit_codes(string $command): void
    {
        [$exit, $stdout] = $this->runCli([$command, '--help']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('--format=', $stdout);
        $this->assertStringContainsString('--output-file=', $stdout);
        $this->assertStringContainsString('Exit codes:', $stdout);
    }

    #[Test]
    public function unknown_command_is_a_usage_error(): void
    {
        [$exit, $stdout, $stderr] = $this->runCli(['unknown']);

        $this->assertSame(2, $exit);
        $this->assertSame('', $stdout);
        $this->assertSame(
            '[Gesso] Unknown command: unknown' . "\n\n"
                . file_get_contents($this->repoRoot . '/tests/fixtures/compatibility/v3-gesso-help.txt'),
            $stderr,
        );
    }

    /**
     * @param list<string> $args
     * @param list<string> $ini `name=value` settings for the child
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private function runCli(array $args, array $ini = []): array
    {
        $command = 'php';
        foreach ($ini as $setting) {
            $command .= ' -d ' . escapeshellarg($setting);
        }
        $command .= ' ' . escapeshellarg($this->repoRoot . '/bin/gesso');
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoRoot);
        if (!is_resource($process)) {
            $this->fail('failed to spawn Gesso CLI');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        return [proc_close($process), $stdout, $stderr];
    }

    /** A spec with this many operations, each with one query parameter (issue #1011). */
    private function writeFuzzSpec(int $operations): string
    {
        $paths = [];
        for ($i = 0; $i < $operations; $i++) {
            $paths["/r{$i}"] = ['get' => [
                'operationId' => "get{$i}",
                'parameters' => [['in' => 'query', 'name' => 'limit', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30]]],
                'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['type' => 'integer']]]]],
            ]];
        }
        $spec = sys_get_temp_dir() . '/gesso-fuzz-' . uniqid('', true) . '.json';
        file_put_contents($spec, json_encode(
            ['openapi' => '3.1.0', 'info' => ['title' => 'fuzz', 'version' => '1'], 'paths' => $paths],
            JSON_THROW_ON_ERROR,
        ));

        return $spec;
    }
}
