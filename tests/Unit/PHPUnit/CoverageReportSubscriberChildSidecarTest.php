<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\PHPUnit;

use PHPUnit\Event\TestRunner\ChildProcessStarted;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\CoverageReportSubscriber;
use Studio\Gesso\PHPUnit\TestRunCompletionTracer;

use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function substr_count;
use function sys_get_temp_dir;

/**
 * Issue #865: a child process's report that cannot be read is reported
 * once and counts as a child that did not report back.
 */
final class CoverageReportSubscriberChildSidecarTest extends TestCase
{
    #[Test]
    public function an_unreadable_child_report_warns_and_keeps_the_fallback(): void
    {
        $dir = sys_get_temp_dir() . '/gesso-child-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        file_put_contents($dir . '/part-a.json', '{not json');
        file_put_contents($dir . '/part-b.json', '{not json either');
        $tracer = new TestRunCompletionTracer();
        $tracer->trace((new ReflectionClass(ChildProcessStarted::class))->newInstanceWithoutConstructor());
        $tracer->trace((new ReflectionClass(ChildProcessStarted::class))->newInstanceWithoutConstructor());
        $stderr = '';

        $subscriber = new CoverageReportSubscriber(
            specs: [],
            outputFile: null,
            consoleOutput: ConsoleOutput::DEFAULT,
            githubSummaryPath: null,
            stderrWriter: static function (string $message) use (&$stderr): void {
                $stderr .= $message;
            },
            baselineCompletionTracer: $tracer,
            childSidecarDir: $dir,
        );
        (new ReflectionMethod(CoverageReportSubscriber::class, 'importChildSidecars'))->invoke($subscriber);

        $this->assertSame(1, substr_count($stderr, '[Gesso] WARNING:'), $stderr);
        $this->assertStringContainsString('2 child process report(s) could not be read', $stderr);
        $this->assertSame(
            '2 child process(es) ran, so process-isolated tests ran where the violation baseline is not applied',
            $tracer->separateProcessReason(),
        );
        $this->assertFileDoesNotExist($dir);
    }
}
