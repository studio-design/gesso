<?php

declare(strict_types=1);

namespace Studio\Gesso\PHPUnit;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use Studio\Gesso\Coverage\TestIndexTracker;

/**
 * Names the test method now running to the test index (issue #1015), before
 * its setUp() so validations there count too. Registered only when
 * `coverage.test_index` is on.
 *
 * @internal Wired by {@see OpenApiCoverageExtension}.
 */
final readonly class TestIndexTestStartedSubscriber implements PreparationStartedSubscriber
{
    public function __construct(private TestIndexTracker $tracker) {}

    public function notify(PreparationStarted $event): void
    {
        $test = $event->test();
        // A PHPT test has no class and method to rerun by.
        if (!$test instanceof TestMethod) {
            $this->tracker->leaveTest();

            return;
        }
        $this->tracker->enterTest($test->className(), $test->methodName(), $test->testData()->hasDataFromDataProvider());
    }
}
