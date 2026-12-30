<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Laravel;

use const E_USER_WARNING;

use Closure;
use ErrorException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Studio\Gesso\Internal\AdvisoryWarning;
use Studio\Gesso\Internal\Diagnostics;

use function fopen;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function stream_get_contents;
use function trigger_error;

/** Issue #1181: Laravel's error handler turns every warning into an ErrorException. */
final class AdvisoryWarningTest extends TestCase
{
    /** @var list<string> */
    private array $received = [];

    #[Test]
    public function it_reaches_the_handler_below_laravels(): void
    {
        $this->withHandlerBelowLaravels($this->recorder(), static fn() => AdvisoryWarning::raise('[OpenAPI Schema] note'));

        $this->assertSame(['[OpenAPI Schema] note'], $this->received);
    }

    #[Test]
    public function laravels_handler_is_back_afterwards(): void
    {
        $this->withHandlerBelowLaravels($this->recorder(), function (): void {
            AdvisoryWarning::raise('note');

            $this->expectExceptionObject(new ErrorException('from the application'));
            trigger_error('from the application', E_USER_WARNING);
        });
    }

    #[Test]
    public function a_handler_set_on_top_of_laravels_receives_it(): void
    {
        set_error_handler($this->recorder());

        try {
            AdvisoryWarning::raise('note');
        } finally {
            restore_error_handler();
        }

        $this->assertSame(['note'], $this->received);
    }

    #[Test]
    public function outside_a_test_it_goes_to_stderr(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        Diagnostics::overrideStderrForTesting($stream);

        try {
            // PHPUnit's handler is absent in an Artisan command.
            $this->withHandlerBelowLaravels(null, static fn() => AdvisoryWarning::raise('note'));
        } finally {
            Diagnostics::overrideStderrForTesting(null);
        }

        rewind($stream);
        $this->assertSame("note\n", stream_get_contents($stream));
    }

    private function withHandlerBelowLaravels(?Closure $below, Closure $run): void
    {
        $laravels = set_error_handler($below);
        set_error_handler($laravels);

        try {
            $run();
        } finally {
            restore_error_handler();
            restore_error_handler();
        }
    }

    private function recorder(): Closure
    {
        return function (int $level, string $message): bool {
            $this->received[] = $message;

            return true;
        };
    }
}
