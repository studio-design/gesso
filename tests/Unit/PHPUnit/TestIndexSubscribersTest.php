<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\PHPUnit\TestIndexTestFinishedSubscriber;

/**
 * Issue #1015: a finished test closes its context. Opening it, for a test
 * method and for a PHPT test, is pinned end to end by
 * TestIndexIntegrationTest.
 */
final class TestIndexSubscribersTest extends TestCase
{
    #[Test]
    public function a_finished_test_closes_the_context(): void
    {
        $tracker = new TestIndexTracker();
        $tracker->enterTest('App\Tests\ATest', 'test_a', false);

        (new TestIndexTestFinishedSubscriber($tracker))->notify((new ReflectionClass(Finished::class))->newInstanceWithoutConstructor());
        $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json');

        $this->assertSame(1, $tracker->reportOn('api')['observationsWithoutTest']);
    }
}
