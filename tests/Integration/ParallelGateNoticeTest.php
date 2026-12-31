<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration;

use const PHP_BINARY;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function fclose;
use function getenv;
use function is_resource;
use function json_encode;
use function proc_close;
use function proc_open;
use function stream_get_contents;

/**
 * Issue #1207: the NOTE is written at shutdown, so each case is its own process.
 */
final class ParallelGateNoticeTest extends TestCase
{
    /** `$argv[1]`: flat settings, `[2]`: whether paratest's SuiteLoader bootstraps, `[3]`: whether the run is partial. */
    private const BOOTSTRAP = <<<'PHP'
        require 'vendor/autoload.php';
        require 'tests/fixtures/paratest/SuiteLoader.php';
        $class = interface_exists(PHPUnit\Runner\Extension\Facade::class)
            ? PHPUnit\Runner\Extension\ExtensionFacade::class
            : PHPUnit\Runner\Extension\Facade::class;
        $bootstrap = static fn() => (new Studio\Gesso\PHPUnit\OpenApiCoverageExtension())->setupExtension(
            new $class(),
            Studio\Gesso\Tests\Helpers\FlatExtensionSettings::parameters([
                'spec_base_path' => 'tests/fixtures/specs',
                'specs' => 'petstore-3.0',
                ...json_decode($argv[1], true),
            ]),
            null,
            $argv[3] === '1' ? Studio\Gesso\Internal\PartialRunDecision::partial('--filter') : null,
        );
        $argv[2] === '1' ? new ParaTest\WrapperRunner\SuiteLoader($bootstrap) : $bootstrap();
        fwrite(STDERR, "tests ran\n");
        PHP;

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function provideThe_parent_process_names_the_gates_after_the_testsCases(): iterable
    {
        yield 'threshold' => [['min_response_coverage' => '90'], 'coverage.min_coverage'];
        yield 'threshold and strict checks' => [
            ['min_endpoint_coverage' => '90', 'strict_required' => 'fail', 'strict_additional_properties' => 'warn'],
            'coverage.min_coverage, strict.required.run, strict.additional_properties.run',
        ];
    }

    /** @return iterable<string, array{array<string, string>, 1?: bool, 2?: bool, 3?: string}> */
    public static function provideNothing_is_printedCases(): iterable
    {
        $gate = ['min_response_coverage' => '90'];

        yield 'no gate configured' => [[]];
        yield 'sequential run or worker' => [$gate, false];
        yield 'partial run' => [$gate, true, true];
        yield 'named shard' => [$gate, true, false, 'shard-1'];
    }

    /** @param array<string, string> $settings */
    #[DataProvider('provideThe_parent_process_names_the_gates_after_the_testsCases')]
    #[Test]
    public function the_parent_process_names_the_gates_after_the_tests(array $settings, string $gates): void
    {
        $this->assertSame(
            "tests ran\n[Gesso] NOTE: this parallel run did not evaluate {$gates}. Run `vendor/bin/gesso coverage:merge` to get the coverage report and the result.\n",
            $this->bootstrap($settings),
        );
    }

    /** @param array<string, string> $settings */
    #[DataProvider('provideNothing_is_printedCases')]
    #[Test]
    public function nothing_is_printed(array $settings, bool $throughParatest = true, bool $partial = false, string $shard = ''): void
    {
        $this->assertSame("tests ran\n", $this->bootstrap($settings, $throughParatest, $partial, $shard));
    }

    /** @param array<string, string> $settings */
    private function bootstrap(array $settings, bool $throughParatest = true, bool $partial = false, string $shard = ''): string
    {
        $process = proc_open(
            [PHP_BINARY, '-r', self::BOOTSTRAP, '--', (string) json_encode((object) $settings), $throughParatest ? '1' : '0', $partial ? '1' : '0'],
            [2 => ['pipe', 'w']],
            $pipes,
            __DIR__ . '/../..',
            ['GESSO_SIDECAR_TOKEN' => $shard, 'TEST_TOKEN' => ''] + getenv(),
        );
        $this->assertTrue(is_resource($process));
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $stderr);

        return $stderr;
    }
}
