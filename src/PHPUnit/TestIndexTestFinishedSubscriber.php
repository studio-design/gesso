<?php

declare(strict_types=1);

namespace Studio\Gesso\PHPUnit;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use Studio\Gesso\Coverage\TestIndexTracker;

/**
 * Ends the test context {@see TestIndexTestStartedSubscriber} opened, so a
 * validation between tests is counted as having none (issue #1015).
 *
 * @internal Wired by {@see OpenApiCoverageExtension}.
 */
final readonly class TestIndexTestFinishedSubscriber implements FinishedSubscriber
{
    public function __construct(private TestIndexTracker $tracker) {}

    public function notify(Finished $event): void
    {
        $this->tracker->leaveTest();
    }
}
