<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Cli;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Stubs\StubGenerator;

use function array_column;
use function array_map;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function mkdir;
use function rmdir;
use function sort;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * An operation the gate demands or the stubs target but coverage has no row
 * for could never be covered, so the three have to select the same ones.
 */
final class CoverageTargetAgreementTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/gesso-coverage-target-' . uniqid('', true);
        mkdir($this->workDir);
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::resetCurrent();
    }

    protected function tearDown(): void
    {
        foreach (['base', 'head', 'coverage'] as $file) {
            @unlink($this->workDir . '/' . $file . '.json');
        }
        rmdir($this->workDir);
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::resetCurrent();
    }

    #[Test]
    public function coverage_gate_and_stubs_select_the_same_operations(): void
    {
        $operation = ['responses' => ['200' => ['description' => 'ok']]];
        $base = ['openapi' => '3.2.0', 'info' => ['title' => 'Files', 'version' => '1'], 'paths' => []];
        $head = $base;
        $head['paths']['/files'] = [
            'get' => $operation,
            'query' => $operation,
            'head' => $operation,
            'options' => $operation,
            'trace' => $operation,
            'additionalOperations' => ['COPY' => $operation],
        ];
        $this->write('base', $base);
        $this->write('head', $head);
        $this->write('coverage', ['schema_version' => 3, 'specs' => ['head' => ['endpoints' => []]]]);

        $expected = ['COPY /files', 'GET /files', 'QUERY /files'];

        $this->assertSame($expected, $this->stubbed($head), 'stubs');
        $this->assertSame($expected, $this->gated(), 'coverage:gate');
        $this->assertSame($expected, $this->covered(), 'coverage');
    }

    /** @return list<string> */
    private function covered(): array
    {
        OpenApiSpecLoader::configure($this->workDir);
        $endpoints = OpenApiCoverageTracker::current()->computeCoverageOn('head')['endpoints'];

        return $this->sorted(array_column($endpoints, 'endpoint'));
    }

    /** @return list<string> */
    private function gated(): array
    {
        $stdout = '';
        $command = new CoverageGateCommand(
            stdoutWriter: static function (string $message) use (&$stdout): void {
                $stdout .= $message;
            },
            stderrWriter: static function (string $message): void {},
        );
        $command->run([
            'base_spec' => $this->workDir . '/base.json',
            'spec' => $this->workDir . '/head.json',
            'coverage' => $this->workDir . '/coverage.json',
            'format' => 'json',
        ]);

        return $this->sorted(array_column(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)['operations'], 'endpoint'));
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<string>
     */
    private function stubbed(array $spec): array
    {
        return $this->sorted(array_map(
            static fn(array $plan): string => $plan['method'] . ' ' . $plan['path'],
            (new StubGenerator())->plan($spec, null),
        ));
    }

    /**
     * @param list<string> $endpoints
     *
     * @return list<string>
     */
    private function sorted(array $endpoints): array
    {
        sort($endpoints);

        return $endpoints;
    }

    /** @param array<string, mixed> $document */
    private function write(string $file, array $document): void
    {
        file_put_contents($this->workDir . '/' . $file . '.json', json_encode($document, JSON_THROW_ON_ERROR));
    }
}
