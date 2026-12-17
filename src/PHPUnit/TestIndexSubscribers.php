<?php

declare(strict_types=1);

namespace Studio\Gesso\PHPUnit;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Subscriber;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\MarkedIncompleteSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use Studio\Gesso\Coverage\TestIndexTracker;

/**
 * Tells the test index which test method is running (issue #1015).
 * Registered only when `coverage.test_index` is on.
 *
 * The context opens before setUp(), so validations there count, and closes on
 * Finished. PHPUnit emits Finished only for a test whose setUp() completed:
 * one skipped, marked incomplete or errored there ends without it, so those
 * events close the context while the test is still unprepared. Otherwise a
 * tearDownAfterClass() would be attributed to it.
 *
 * @internal Wired by {@see OpenApiCoverageExtension}.
 */
final class TestIndexSubscribers
{
    private function __construct() {}

    /** @return list<Subscriber> */
    public static function for(TestIndexTracker $tracker): array
    {
        return [
            new readonly class ($tracker) implements PreparationStartedSubscriber {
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
            },
            new readonly class ($tracker) implements PreparedSubscriber {
                public function __construct(private TestIndexTracker $tracker) {}

                public function notify(Prepared $event): void
                {
                    $this->tracker->markPrepared();
                }
            },
            new readonly class ($tracker) implements FinishedSubscriber {
                public function __construct(private TestIndexTracker $tracker) {}

                public function notify(Finished $event): void
                {
                    $this->tracker->leaveTest();
                }
            },
            new readonly class ($tracker) implements SkippedSubscriber {
                public function __construct(private TestIndexTracker $tracker) {}

                public function notify(Skipped $event): void
                {
                    $this->tracker->leaveUnpreparedTest();
                }
            },
            new readonly class ($tracker) implements MarkedIncompleteSubscriber {
                public function __construct(private TestIndexTracker $tracker) {}

                public function notify(MarkedIncomplete $event): void
                {
                    $this->tracker->leaveUnpreparedTest();
                }
            },
            new readonly class ($tracker) implements ErroredSubscriber {
                public function __construct(private TestIndexTracker $tracker) {}

                public function notify(Errored $event): void
                {
                    $this->tracker->leaveUnpreparedTest();
                }
            },
        ];
    }
}
