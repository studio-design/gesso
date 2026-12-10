<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Build;

use const PHP_BINARY;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function fclose;
use function file_put_contents;
use function is_resource;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rmdir;
use function stream_get_contents;
use function sys_get_temp_dir;
use function unlink;
use function var_export;

final class BenchmarkComparisonTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/gesso-bench-compare-' . bin2hex(random_bytes(6));
        mkdir("{$this->root}/base/benchmarks", recursive: true);
        mkdir("{$this->root}/head/benchmarks", recursive: true);
    }

    protected function tearDown(): void
    {
        foreach (['base', 'head'] as $side) {
            @unlink("{$this->root}/{$side}/benchmarks/validate-response.php");
            rmdir("{$this->root}/{$side}/benchmarks");
            rmdir("{$this->root}/{$side}");
        }
        rmdir($this->root);
    }

    #[Test]
    public function peak_memory_growth_past_the_gate_fails_the_job(): void
    {
        $this->benchmark('base', '{"row peak (bytes)": 1000, "row (µs)": 10}');
        $this->benchmark('head', '{"row peak (bytes)": 1020, "row (µs)": 10}');

        [$status, $stdout] = $this->compare();

        $this->assertSame(1, $status);
        $this->assertStringContainsString('+2.00%', $stdout);
    }

    #[Test]
    public function slower_time_with_equal_memory_passes(): void
    {
        $this->benchmark('base', '{"row peak (bytes)": 1000, "row (µs)": 10}');
        $this->benchmark('head', '{"row peak (bytes)": 1000, "row (µs)": 15}');

        [$status, $stdout] = $this->compare();

        $this->assertSame(0, $status);
        $this->assertStringContainsString('+50.00%', $stdout);
    }

    #[Test]
    public function a_failure_on_the_base_is_reported_not_fatal(): void
    {
        $this->benchmark('base', null);
        $this->benchmark('head', '{"row peak (bytes)": 1000}');

        [$status, $stdout, $stderr] = $this->compare();

        $this->assertSame(0, $status);
        $this->assertStringContainsString('n/a', $stdout);
        // The gate could not run: annotated, not silent.
        $this->assertStringContainsString('::warning::benchmarks/validate-response.php', $stderr);
    }

    #[Test]
    public function a_failure_on_the_head_fails_the_job(): void
    {
        $this->benchmark('base', '{"row peak (bytes)": 1000}');
        $this->benchmark('head', null);

        [$status] = $this->compare();

        $this->assertSame(1, $status);
    }

    /** A fake validate-response.php: prints $json, or exits 1 when it is null. */
    private function benchmark(string $side, ?string $json): void
    {
        $body = $json === null ? 'exit(1);' : 'echo ' . var_export($json, true) . ';';
        file_put_contents("{$this->root}/{$side}/benchmarks/validate-response.php", "<?php {$body}\n");
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function compare(): array
    {
        // Relative directories, as the workflow passes them.
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/compare-benchmarks.php', 'base', 'head', '--pairs=1'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            $this->fail('could not start scripts/compare-benchmarks.php');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
