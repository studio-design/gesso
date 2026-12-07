<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\TrackerStaticBackup;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\BackupStaticProperties;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Tests\Integration\CoverageTrackerStaticBackupTest;

use function array_keys;
use function class_exists;
use function file_put_contents;
use function getenv;
use function json_encode;

/**
 * Two consecutive tests under static backup, run by
 * {@see CoverageTrackerStaticBackupTest}: each records a different path and
 * a different deprecation id; the second first writes what survived the
 * first to `state.json`.
 */
#[BackupStaticProperties(true)]
final class RecordingTest extends TestCase
{
    #[Test]
    public function the_first_test_records(): void
    {
        $GLOBALS['gesso_tracker_loaded_before_first_test'] = class_exists(OpenApiCoverageTracker::class, false);
        $GLOBALS['gesso_deprecations_loaded_before_first_test'] = class_exists(Deprecations::class, false);
        $this->record('/body/null', 'fixture.first');
    }

    #[Test]
    #[Depends('the_first_test_records')]
    public function the_next_test_records(): void
    {
        $dir = getenv('GESSO_TRACKER_CASE_DIR');
        if ($dir === false || $dir === '') {
            $this->fail('GESSO_TRACKER_CASE_DIR is not set; run this fixture through ' . CoverageTrackerStaticBackupTest::class . '.');
        }
        file_put_contents($dir . '/state.json', json_encode([
            'tracker loaded before the first test' => $GLOBALS['gesso_tracker_loaded_before_first_test'],
            'deprecations loaded before the first test' => $GLOBALS['gesso_deprecations_loaded_before_first_test'],
            'covered seen by the next test' => array_keys(OpenApiCoverageTracker::current()->getCoveredOn()['psr7'] ?? []),
            'deprecations seen by the next test' => Deprecations::counts(),
        ], JSON_THROW_ON_ERROR));
        $this->record('/body/scalar', 'fixture.second');
    }

    /** Record, and check it was recorded, so a loss seen later is the restore's. */
    private function record(string $path, string $deprecation): void
    {
        OpenApiCoverageTracker::current()->recordResponseOn('psr7', 'GET', $path, '200', 'application/json', schemaValidated: true);
        Deprecations::notice($deprecation, 'The ' . $deprecation . ' fixture surface', 'nothing', '3.0');
        $this->assertArrayHasKey('GET ' . $path, OpenApiCoverageTracker::current()->getCoveredOn()['psr7'] ?? []);
        $this->assertSame(1, Deprecations::counts()[$deprecation] ?? null);
    }
}
