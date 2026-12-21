<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\PHPUnit\TestIndexSubscribers;

/**
 * Issue #1015: when the test context closes. Opening it, and a setUp() that
 * skips or throws, are pinned end to end by TestIndexIntegrationTest.
 */
final class TestIndexSubscribersTest extends TestCase
{
    #[Test]
    public function a_finished_test_closes_the_context(): void
    {
        $tracker = self::inTest();
        foreach (TestIndexSubscribers::for($tracker) as $subscriber) {
            if ($subscriber instanceof FinishedSubscriber) {
                $subscriber->notify((new ReflectionClass(Finished::class))->newInstanceWithoutConstructor());
            }
        }

        $this->assertSame(1, self::observationsWithoutTest($tracker));
    }

    #[Test]
    public function a_test_stopped_before_set_up_completed_closes_the_context(): void
    {
        $tracker = self::inTest();
        $tracker->leaveUnpreparedTest();

        $this->assertSame(1, self::observationsWithoutTest($tracker));
    }

    /** A test skipped in its body still owns what its tearDown() validates. */
    #[Test]
    public function a_prepared_test_keeps_the_context_until_it_finishes(): void
    {
        $tracker = self::inTest();
        $tracker->markPrepared();
        $tracker->leaveUnpreparedTest();

        $this->assertSame(0, self::observationsWithoutTest($tracker));
    }

    private static function inTest(): TestIndexTracker
    {
        $tracker = new TestIndexTracker();
        $tracker->enterTest('App\Tests\ATest', 'test_a', false);

        return $tracker;
    }

    private static function observationsWithoutTest(TestIndexTracker $tracker): int
    {
        $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json');

        return $tracker->reportOn('api')['observationsWithoutTest'];
    }
}
