<?php

declare(strict_types=1);

namespace Studio\Gesso\PHPUnit;

use PHPUnit\Event\Event;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\TestRunner\ChildProcessStarted;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestSuite\Skipped as TestSuiteSkipped;
use PHPUnit\Event\Tracer\Tracer;

use function implode;
use function sprintf;

/**
 * Observes whether every planned test in the run actually completed
 * cleanly (issue #402 review). Partial-run detection only reads PHPUnit's
 * *selection* signals (--filter, --testsuite, …); at runtime the suite can
 * still be truncated — so a baseline entry that went unhit proves nothing
 * and must not be reported as stale.
 *
 * Two complementary signals:
 *
 *  - The planned test count from `TestRunner\ExecutionStarted` compared
 *    against the number of `Test\Finished` events. A paratest worker emits
 *    `ExecutionStarted` once per test file it runs, so the counts add up
 *    (issue #740); a sequential run emits it once. This catches every
 *    interruption path regardless of reason — --stop-on-failure as well as
 *    --stop-on-warning / -risky / -deprecation / -notice / -defect, and
 *    class-hook failures that prevent tests from running at all.
 *  - The defect outcomes themselves (failed / errored / skipped /
 *    incomplete tests, plus `TestSuite\Skipped` for class-level requirement
 *    skips): even when every planned test "finished", a failed test's
 *    later assertions never ran.
 *
 * Separately it counts child processes (issue #858): a process-isolated
 * test runs where Gesso's extension is not bootstrapped, so its baselined
 * violations are neither suppressed, counted as hits, nor generated. It is
 * kept out of {@see completedCleanly()}, which the coverage-baseline gate
 * also reads, so that gate keeps its behaviour. On PHPUnit 13.4+ the
 * extension runs in the child too and reports back (issue #865); only the
 * children that did not report count.
 *
 * Registered as a tracer (not per-event subscribers) because PHPUnit's
 * subscriber interfaces declare incompatible `notify()` signatures, so one
 * class cannot implement several of them.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class TestRunCompletionTracer implements Tracer
{
    private ?int $plannedTests = null;
    private int $finishedTests = 0;
    private int $errored = 0;
    private int $failed = 0;
    private int $skipped = 0;
    private int $incomplete = 0;
    private int $suitesSkipped = 0;
    private int $childProcesses = 0;
    private int $childProcessesReported = 0;

    public function trace(Event $event): void
    {
        match (true) {
            $event instanceof ExecutionStarted => $this->plannedTests = ($this->plannedTests ?? 0) + $event->testSuite()->count(),
            $event instanceof Finished => $this->finishedTests++,
            $event instanceof Errored => $this->errored++,
            $event instanceof Failed => $this->failed++,
            $event instanceof Skipped => $this->skipped++,
            $event instanceof MarkedIncomplete => $this->incomplete++,
            $event instanceof TestSuiteSkipped => $this->suitesSkipped++,
            $event instanceof ChildProcessStarted => $this->childProcesses++,
            default => null,
        };
    }

    /** Tests planned so far, or null before the first `ExecutionStarted`. */
    public function plannedTests(): ?int
    {
        return $this->plannedTests;
    }

    /** Issue #865: child processes whose observations reached this process. */
    public function childProcessesReported(int $count): void
    {
        $this->childProcessesReported += $count;
    }

    /**
     * Why the violation baseline cannot judge this run, or null when every
     * test ran in this process or in a child that reported back. PHPUnit
     * starts a child process per process-isolated test (and several per PHPT
     * test, none of which report); PHPUnit 12.0's event carries no reason, so
     * any child process counts.
     */
    public function separateProcessReason(): ?string
    {
        return match (true) {
            $this->childProcesses <= $this->childProcessesReported => null,
            $this->childProcessesReported === 0 => sprintf('%d child process(es) ran, so process-isolated tests ran where the violation baseline is not applied', $this->childProcesses),
            default => sprintf(
                '%d of %d child process(es) did not report back, so process-isolated tests ran where the violation baseline is not applied',
                $this->childProcesses - $this->childProcessesReported,
                $this->childProcesses,
            ),
        };
    }

    public function completedCleanly(): bool
    {
        return $this->plannedTests !== null &&
            $this->finishedTests === $this->plannedTests &&
            $this->errored + $this->failed + $this->skipped + $this->incomplete === 0 &&
            $this->suitesSkipped === 0;
    }

    /**
     * Why the run is not clean, as a compact list — e.g.
     * `2 failed, 1 skipped, 3 of 4 tests finished`.
     */
    public function describe(): string
    {
        $parts = [];
        foreach ([
            'errored' => $this->errored,
            'failed' => $this->failed,
            'skipped' => $this->skipped,
            'incomplete' => $this->incomplete,
        ] as $kind => $count) {
            if ($count > 0) {
                $parts[] = sprintf('%d %s', $count, $kind);
            }
        }
        if ($this->suitesSkipped > 0) {
            $parts[] = sprintf('%d test suite(s) skipped', $this->suitesSkipped);
        }
        if ($this->plannedTests === null) {
            $parts[] = 'test plan unknown';
        } elseif ($this->finishedTests !== $this->plannedTests) {
            $parts[] = sprintf('%d of %d tests finished', $this->finishedTests, $this->plannedTests);
        }

        return implode(', ', $parts);
    }
}
