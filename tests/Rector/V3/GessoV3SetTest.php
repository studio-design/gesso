<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Rector\V3;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use Rector\Testing\PHPUnit\AbstractRectorTestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Rector\GessoSetList;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_map;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function ob_get_clean;
use function ob_start;
use function preg_match_all;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class GessoV3SetTest extends AbstractRectorTestCase
{
    /** @return Iterator<array-key, array{string}> */
    public static function provideCases(): iterable
    {
        return self::yieldFilesFromDirectory(__DIR__ . '/Fixture');
    }

    #[DataProvider('provideCases')]
    public function test(string $filePath): void
    {
        $this->doTestFile($filePath);
    }

    #[DataProvider('provideCases')]
    public function test_second_run_changes_nothing(string $filePath): void
    {
        $temporary = (string) tempnam(sys_get_temp_dir(), 'gesso-rector');
        $fixture = $temporary . '.php.inc';
        // A fixture without a separator expects no change, so it is its own output.
        $parts = explode("-----\n", (string) file_get_contents($filePath));
        file_put_contents($fixture, $parts[1] ?? $parts[0]);

        try {
            $this->doTestFile($fixture);
        } finally {
            unlink($fixture);
            unlink($temporary);
        }
    }

    /**
     * A constant expression cannot hold a closure on PHP 8.3, and an array or
     * string that is not known to be a callable may be data: both keep their
     * code and are named in the output, once each.
     */
    public function test_static_tracker_callables_left_for_manual_migration_are_reported(): void
    {
        ob_start();

        try {
            $this->doTestFile(__DIR__ . '/FixtureReported/static_tracker_left_alone.php.inc');
        } finally {
            $output = (string) ob_get_clean();
        }

        preg_match_all('/static_tracker_left_alone\.php:(\d+) .*current\(\)->(\w+)\(\)/', $output, $reports);
        $this->assertSame([
            ['5', 'recordRequestOn'],
            ['9', 'recordRequestOn'],
            ['19', 'recordResponseOn'],
            ['22', 'getCoveredOn'],
            ['24', 'computeCoverageOn'],
            ['27', 'hasAnyCoverageOn'],
            ['30', 'recordRequestOn'],
            ['31', 'recordRequestOn'],
            ['32', 'recordRequestOn'],
            ['34', 'recordRequestOn'],
            ['41', 'recordRequestOn'],
            ['50', 'getCoveredOn'],
            ['52', 'computeCoverageOn'],
        ], array_map(null, $reports[1], $reports[2]), $output);
    }

    /**
     * Runs the assignments `static_tracker_callables.php.inc` pins as output:
     * one per way to write a callable.
     */
    public function test_a_rewritten_callable_uses_the_tracker_installed_after_it_was_taken(): void
    {
        $output = explode("-----\n", (string) file_get_contents(__DIR__ . '/Fixture/static_tracker_callables.php.inc'))[1];
        $script = (string) tempnam(sys_get_temp_dir(), 'gesso-rector');
        file_put_contents($script, explode('array_map(', $output)[0] . 'return [$firstClass, $array, $stringInArray, $string, $concatenated];');
        OpenApiCoverageTracker::resetCurrent();

        try {
            $before = OpenApiCoverageTracker::current();
            [$recordRequest, $recordResponse, $hasAnyCoverage, $getCovered, $computeCoverage] = require $script;
            $after = new OpenApiCoverageTracker();
            OpenApiCoverageTracker::setCurrent($after);
            OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');

            $recordRequest(path: '/body/scalar', method: 'GET', specName: 'psr7');
            $recordResponse('psr7', 'GET', '/body/scalar', '200', 'application/json', true);

            $this->assertSame(['psr7' => ['GET /body/scalar' => true]], $after->getCoveredOn());
            $this->assertSame([], $before->getCoveredOn());
            $this->assertTrue($hasAnyCoverage('psr7'));
            $this->assertSame($after->getCoveredOn(), $getCovered());
            $this->assertSame(1, $computeCoverage('psr7')['responseCovered']);
        } finally {
            OpenApiCoverageTracker::resetCurrent();
            OpenApiSpecLoader::reset();
            unlink($script);
        }
    }

    public function provideConfigFilePath(): string
    {
        return GessoSetList::V3;
    }
}
