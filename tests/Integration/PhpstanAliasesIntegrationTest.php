<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\PhpstanAliasesCommand;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\RemovesDirectories;

use function dirname;
use function fclose;
use function file;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function json_decode;
use function ksort;
use function mkdir;
use function preg_match_all;
use function proc_close;
use function proc_open;
use function sprintf;
use function str_contains;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;

/**
 * The generated file loads into the PHPStan this repository requires, every
 * alias in it parses, and PHPStan reports the contract breaks the aliases
 * exist to catch (issue #738).
 */
final class PhpstanAliasesIntegrationTest extends TestCase
{
    use RemovesDirectories;

    private const FIXTURES = __DIR__ . '/../fixtures/Phpstan/Aliases';
    private string $dir;

    protected function setUp(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSchemaConverter::resetWarningStateForTesting();
        $this->dir = sys_get_temp_dir() . '/gesso-phpstan-aliases-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        OpenApiSchemaConverter::resetWarningStateForTesting();
        $this->removeDir($this->dir);
    }

    #[Test]
    public function phpstan_loads_every_alias_and_reports_each_contract_break(): void
    {
        $sink = static function (string $message): void {};
        $exit = (new PhpstanAliasesCommand($sink, $sink))->run(PhpstanAliasesCommand::parseArgv([
            '--spec=' . __DIR__ . '/../fixtures/specs/phpstan-aliases.json',
            '--output-file=' . $this->dir . '/aliases.neon',
        ]));
        $this->assertSame(0, $exit);

        // A global alias is only parsed where it is used, so use every one.
        preg_match_all('/^\t\t(\w+): /m', (string) file_get_contents($this->dir . '/aliases.neon'), $names);
        $this->assertNotEmpty($names[1]);
        $probe = "<?php\n\nfinal class GessoAliasProbe\n{\n";
        foreach ($names[1] as $i => $name) {
            $probe .= sprintf("    /** @param %s \$value */\n    public function use%d(mixed \$value): void {}\n", $name, $i);
        }
        file_put_contents($this->dir . '/Probe.php', $probe . "}\n");

        $repo = dirname(__DIR__, 2);
        file_put_contents($this->dir . '/phpstan.neon', implode("\n", [
            'includes:',
            '    - ' . $this->dir . '/aliases.neon',
            '    - ' . $repo . '/vendor/phpstan/phpstan/conf/bleedingEdge.neon',
            'parameters:',
            '    level: 8',
            '    tmpDir: ' . $this->dir . '/cache',
            '    paths:',
            '        - ' . $this->dir . '/Probe.php',
            '        - ' . self::FIXTURES,
            '',
        ]));

        $process = proc_open(
            [PHP_BINARY, $repo . '/vendor/phpstan/phpstan/phpstan', 'analyse', '-c', $this->dir . '/phpstan.neon', '--error-format=json', '--no-progress', '--memory-limit=1G'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $repo,
        );
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $report = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report, $stderr);
        $this->assertSame([], $report['errors'], 'PHPStan could not load the configuration or the aliases');

        $reported = [];
        foreach ($report['files'] as $path => $file) {
            foreach ($file['messages'] as $message) {
                $this->assertIsString($message['identifier'] ?? null, $message['message']);
                $reported[$this->relative((string) $path)][] = $message['line'];
            }
        }
        ksort($reported);

        $expected = [];
        foreach (file(self::FIXTURES . '/Violating.php') ?: [] as $index => $line) {
            if (str_contains($line, '// reported')) {
                $expected['Violating.php'][] = $index + 1;
            }
        }
        $this->assertCount(5, $expected['Violating.php']);
        // Nothing in Conforming.php or the probe: what the spec allows passes.
        $this->assertSame($expected, $reported);
    }

    private function relative(string $path): string
    {
        foreach (['Probe.php', 'Conforming.php', 'Violating.php'] as $file) {
            if (str_contains($path, '/' . $file)) {
                return $file;
            }
        }

        return $path;
    }
}
