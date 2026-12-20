<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Event\Event;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\TestRunner\ChildProcessStarted;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestSuite\Skipped as TestSuiteSkipped;
use PHPUnit\Event\TestSuite\TestSuite;
use PHPUnit\Event\TestSuite\TestSuiteWithName;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Studio\Gesso\PHPUnit\OpenApiCoverageExtension;
use Studio\Gesso\PHPUnit\TestRunCompletionTracer;

use function class_implements;
use function interface_exists;

class TestRunCompletionTracerTest extends TestCase
{
    /** PHPUnit 13.4+ only; a string, so PHPStan on PHPUnit 12 resolves no missing class. */
    private const CHILD_PROCESS_EXTENSION = 'PHPUnit\\Runner\\Extension\\ChildProcessExtension';

    #[Test]
    public function a_tracer_that_never_saw_the_test_plan_is_not_clean(): void
    {
        $tracer = new TestRunCompletionTracer();

        $this->assertFalse($tracer->completedCleanly());
        $this->assertSame('test plan unknown', $tracer->describe());
    }

    #[Test]
    public function a_run_where_every_planned_test_finished_without_defects_is_clean(): void
    {
        $tracer = new TestRunCompletionTracer();
        $tracer->trace($this->executionStarted(2));
        $tracer->trace($this->event(Finished::class));
        $tracer->trace($this->event(Finished::class));

        $this->assertTrue($tracer->completedCleanly());
    }

    #[Test]
    public function a_paratest_worker_plan_adds_up_across_its_test_files(): void
    {
        // Issue #740: a paratest worker emits ExecutionStarted once per test
        // file but ExecutionFinished once.
        $tracer = new TestRunCompletionTracer();
        $tracer->trace($this->executionStarted(2));
        $tracer->trace($this->executionStarted(3));
        for ($i = 0; $i < 4; $i++) {
            $tracer->trace($this->event(Finished::class));
        }

        $this->assertFalse($tracer->completedCleanly());
        $this->assertSame('4 of 5 tests finished', $tracer->describe());

        $tracer->trace($this->event(Finished::class));
        $this->assertTrue($tracer->completedCleanly());
    }

    #[Test]
    public function an_interrupted_run_without_outcome_defects_is_not_clean(): void
    {
        // --stop-on-warning / --stop-on-risky / --stop-on-deprecation /
        // --stop-on-notice abort the suite without emitting any of the four
        // outcome-defect events; the planned-vs-finished comparison must
        // catch the truncation regardless of the interruption reason.
        $tracer = new TestRunCompletionTracer();
        $tracer->trace($this->executionStarted(3));
        $tracer->trace($this->event(Finished::class));
        $tracer->trace($this->event(Finished::class));

        $this->assertFalse($tracer->completedCleanly());
        $this->assertSame('2 of 3 tests finished', $tracer->describe());
    }

    #[Test]
    public function failed_errored_skipped_and_incomplete_tests_are_defects_even_on_a_complete_run(): void
    {
        foreach ([Failed::class, Errored::class, Skipped::class, MarkedIncomplete::class] as $eventClass) {
            $tracer = new TestRunCompletionTracer();
            $tracer->trace($this->executionStarted(1));
            $tracer->trace($this->event($eventClass));
            $tracer->trace($this->event(Finished::class));

            $this->assertFalse($tracer->completedCleanly(), $eventClass . ' must count as a defect');
        }
    }

    #[Test]
    public function a_skipped_test_suite_is_not_clean(): void
    {
        // Class-level requirement skips surface as TestSuite\Skipped; their
        // tests never run individually.
        $tracer = new TestRunCompletionTracer();
        $tracer->trace($this->executionStarted(0));
        $tracer->trace($this->event(TestSuiteSkipped::class));

        $this->assertFalse($tracer->completedCleanly());
        $this->assertSame('1 test suite(s) skipped', $tracer->describe());
    }

    #[Test]
    public function describe_combines_defect_kinds_and_the_finished_count(): void
    {
        $tracer = new TestRunCompletionTracer();
        $tracer->trace($this->executionStarted(4));
        $tracer->trace($this->event(Failed::class));
        $tracer->trace($this->event(Failed::class));
        $tracer->trace($this->event(Skipped::class));
        $tracer->trace($this->event(Finished::class));
        $tracer->trace($this->event(Finished::class));
        $tracer->trace($this->event(Finished::class));

        $this->assertSame('2 failed, 1 skipped, 3 of 4 tests finished', $tracer->describe());
    }

    #[Test]
    public function a_run_without_child_processes_has_no_separate_process_reason(): void
    {
        $this->assertNull((new TestRunCompletionTracer())->separateProcessReason());
    }

    #[Test]
    public function child_processes_that_reported_nothing_keep_the_issue_858_reason(): void
    {
        $tracer = $this->tracerWithChildProcesses(2);

        $this->assertSame(
            '2 child process(es) ran, so process-isolated tests ran where the violation baseline is not applied',
            $tracer->separateProcessReason(),
        );
    }

    #[Test]
    public function child_processes_that_all_reported_back_leave_no_reason(): void
    {
        // Issue #865: PHPUnit 13.4+ child processes hand their observations back.
        $tracer = $this->tracerWithChildProcesses(2);
        $tracer->childProcessesReported(1);
        $tracer->childProcessesReported(1);

        $this->assertNull($tracer->separateProcessReason());
    }

    #[Test]
    public function a_child_process_that_did_not_report_back_is_named(): void
    {
        $tracer = $this->tracerWithChildProcesses(2);
        $tracer->childProcessesReported(1);

        $this->assertSame(
            '1 of 2 child process(es) did not report back, so process-isolated tests ran where the violation baseline is not applied',
            $tracer->separateProcessReason(),
        );
    }

    #[Test]
    public function the_extension_is_a_child_process_extension_where_phpunit_has_one(): void
    {
        $this->assertSame(
            interface_exists(self::CHILD_PROCESS_EXTENSION),
            isset(class_implements(OpenApiCoverageExtension::class)[self::CHILD_PROCESS_EXTENSION]),
        );
    }

    private function tracerWithChildProcesses(int $count): TestRunCompletionTracer
    {
        $tracer = new TestRunCompletionTracer();
        for ($i = 0; $i < $count; $i++) {
            $tracer->trace($this->event(ChildProcessStarted::class));
        }

        return $tracer;
    }

    private function executionStarted(int $plannedTests): ExecutionStarted
    {
        $suite = (new ReflectionClass(TestSuiteWithName::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(TestSuite::class, 'count'))->setValue($suite, $plannedTests);

        $event = (new ReflectionClass(ExecutionStarted::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ExecutionStarted::class, 'testSuite'))->setValue($event, $suite);

        return $event;
    }

    /**
     * @template T of Event
     *
     * @param class-string<T> $eventClass
     *
     * @return T
     */
    private function event(string $eventClass): Event
    {
        return (new ReflectionClass($eventClass))->newInstanceWithoutConstructor();
    }
}
