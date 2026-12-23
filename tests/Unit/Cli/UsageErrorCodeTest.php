<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\BaselineDiffCommand;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Cli\ExplainCommand;
use Studio\Gesso\Cli\FuzzExportCommand;
use Studio\Gesso\Cli\PhpstanAliasesCommand;
use Studio\Gesso\Cli\StubsCommand;
use Studio\Gesso\Cli\SuggestCommand;
use Studio\Gesso\Cli\TrafficCheckCommand;
use Studio\Gesso\Coverage\JsonCoverageRenderer;

use function array_map;
use function file_put_contents;
use function glob;
use function is_dir;
use function json_encode;
use function mkdir;
use function preg_match;
use function rmdir;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * Issue #694: a command that exits 2 prints a failure code when a file or a
 * spec is the problem, and none when the command line is. Several `catch`
 * blocks see both kinds, so the code has to follow the exception.
 */
final class UsageErrorCodeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/gesso-usage-code-' . uniqid('', true);
        mkdir($this->dir . '/traffic', 0o777, true);
        mkdir($this->dir . '/empty');
        $spec = ['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/a' => ['get' => ['responses' => ['200' => ['description' => 'ok']]]]]];
        $files = [
            'ok.json' => json_encode($spec, JSON_THROW_ON_ERROR),
            'v9.json' => json_encode(['openapi' => '9.0.0'] + $spec, JSON_THROW_ON_ERROR),
            'broken.json' => '{',
            'coverage.json' => json_encode(['schema_version' => JsonCoverageRenderer::SCHEMA_VERSION, 'specs' => ['ok' => ['endpoints' => []]]], JSON_THROW_ON_ERROR),
            'unknown-key.php' => "<?php return ['nope' => 1];",
            'syntax-error.php' => '<?php return [;',
            'traffic/traffic-1.jsonl' => "{\n",
        ];
        foreach ($files as $name => $contents) {
            file_put_contents($this->dir . '/' . $name, $contents);
        }
    }

    protected function tearDown(): void
    {
        foreach (['/traffic', '/empty', ''] as $sub) {
            foreach (glob($this->dir . $sub . '/*') ?: [] as $path) {
                is_dir($path) ? rmdir($path) : unlink($path);
            }
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /** @return iterable<string, array{class-string, list<string>, null|string}> */
    public static function provideOnly_a_file_or_spec_problem_carries_a_codeCases(): iterable
    {
        $gate = ['--base-spec={d}/ok.json', '--spec={d}/ok.json'];
        yield 'gate: unknown option' => [CoverageGateCommand::class, ['--nope'], null];
        yield 'gate: no config file' => [CoverageGateCommand::class, ['--config={d}/absent.php'], 'GSO010'];
        yield 'gate: config that does not parse' => [CoverageGateCommand::class, ['--config={d}/syntax-error.php'], 'GSO010'];
        yield 'gate: config with an unknown key' => [CoverageGateCommand::class, ['--config={d}/unknown-key.php'], 'GSO901'];
        yield 'gate: no spec' => [CoverageGateCommand::class, ['--base-spec={d}/absent.json', '--spec={d}/ok.json', '--coverage={d}/coverage.json'], 'GSO011'];
        yield 'gate: unsupported OpenAPI version' => [CoverageGateCommand::class, ['--base-spec={d}/v9.json', '--spec={d}/ok.json', '--coverage={d}/coverage.json'], 'GSO011'];
        yield 'gate: broken coverage' => [CoverageGateCommand::class, [...$gate, '--coverage={d}/broken.json'], 'GSO010'];
        yield 'gate: wrong --spec-name' => [CoverageGateCommand::class, [...$gate, '--coverage={d}/coverage.json', '--spec-name=other'], null];

        yield 'doctor: no spec given' => [DoctorCommand::class, [], null];
        yield 'doctor: no config file' => [DoctorCommand::class, ['--config={d}/absent.php'], 'GSO010'];
        yield 'doctor: bad --local-ref-root' => [DoctorCommand::class, ['--spec={d}/ok.json', '--local-ref-root={d}/absent'], null];

        yield 'traffic: config with an unknown key' => [TrafficCheckCommand::class, ['--config={d}/unknown-key.php'], 'GSO901'];
        $traffic = ['--base-spec={d}/ok.json', '--spec={d}/ok.json'];
        yield 'traffic: missing flag' => [TrafficCheckCommand::class, $traffic, null];
        yield 'traffic: no directory' => [TrafficCheckCommand::class, [...$traffic, '--traffic-dir={d}/absent'], 'GSO010'];
        yield 'traffic: empty directory' => [TrafficCheckCommand::class, [...$traffic, '--traffic-dir={d}/empty'], 'GSO010'];
        yield 'traffic: broken record' => [TrafficCheckCommand::class, [...$traffic, '--traffic-dir={d}/traffic'], 'GSO010'];
        yield 'traffic: broken spec' => [TrafficCheckCommand::class, ['--base-spec={d}/broken.json', '--spec={d}/ok.json', '--traffic-dir={d}/traffic'], 'GSO011'];

        yield 'stubs: bad --request-prefix' => [StubsCommand::class, ['--spec={d}/ok.json', '--request-prefix=api'], null];
        yield 'stubs: broken spec' => [StubsCommand::class, ['--spec={d}/broken.json'], 'GSO011'];
        yield 'stubs: no coverage' => [StubsCommand::class, ['--spec={d}/ok.json', '--coverage={d}/absent.json'], 'GSO010'];
        yield 'stubs: wrong --spec-name' => [StubsCommand::class, ['--spec={d}/ok.json', '--coverage={d}/coverage.json', '--spec-name=other'], null];

        yield 'suggest: broken spec' => [SuggestCommand::class, ['--spec={d}/broken.json', '--coverage={d}/coverage.json'], 'GSO011'];
        yield 'suggest: broken coverage' => [SuggestCommand::class, ['--spec={d}/ok.json', '--coverage={d}/broken.json'], 'GSO010'];
        yield 'suggest: coverage without a test index' => [SuggestCommand::class, ['--spec={d}/ok.json', '--coverage={d}/coverage.json'], 'GSO010'];
        yield 'suggest: wrong --spec-name' => [SuggestCommand::class, ['--spec={d}/ok.json', '--coverage={d}/coverage.json', '--spec-name=other'], null];

        yield 'fuzz: bad --seed' => [FuzzExportCommand::class, ['--spec={d}/ok.json', '--seed=x'], null];
        yield 'fuzz: broken spec' => [FuzzExportCommand::class, ['--spec={d}/broken.json'], 'GSO011'];
        yield 'aliases: bad --prefix' => [PhpstanAliasesCommand::class, ['--spec={d}/ok.json', '--prefix=1'], null];
        yield 'aliases: unsupported OpenAPI version' => [PhpstanAliasesCommand::class, ['--spec={d}/v9.json'], 'GSO011'];
        yield 'baseline: missing flag' => [BaselineDiffCommand::class, ['--base={d}/broken.json'], null];
        yield 'baseline: broken file' => [BaselineDiffCommand::class, ['--base={d}/broken.json', '--head={d}/ok.json'], 'GSO010'];
        yield 'explain: unwritable report' => [ExplainCommand::class, ['--output-file={d}/absent/out.txt'], 'GSO010'];
    }

    /**
     * @param class-string $command
     * @param list<string> $argv
     */
    #[DataProvider('provideOnly_a_file_or_spec_problem_carries_a_codeCases')]
    #[Test]
    public function only_a_file_or_spec_problem_carries_a_code(string $command, array $argv, ?string $code): void
    {
        $stderr = '';
        $stdout = '';
        $argv = array_map(fn(string $arg): string => str_replace('{d}', $this->dir, $arg), $argv);
        $exit = (new $command(
            static function (string $m) use (&$stdout): void {
                $stdout .= $m;
            },
            static function (string $m) use (&$stderr): void {
                $stderr .= $m;
            },
        ))->run($command::parseArgv($argv));

        $this->assertSame(2, $exit, $stderr);
        $this->assertSame('', $stdout);
        $this->assertStringEndsWith("\n\n" . $command::usage(), $stderr);
        $this->assertSame(1, preg_match('/^\[[A-Za-z ]+\] (?:\[(GSO\d{3})\] )?\S/', $stderr, $match), $stderr);
        $this->assertSame($code, $match[1] ?? null, $stderr);
    }
}
