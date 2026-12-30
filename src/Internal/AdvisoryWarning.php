<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const E_USER_WARNING;

use Closure;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use ReflectionFunction;

use function array_reverse;
use function defined;
use function restore_error_handler;
use function set_error_handler;
use function trigger_error;

/**
 * The single emitter for Gesso's `E_USER_WARNING` channel.
 *
 * Such a warning names something Gesso cannot check, and PHPUnit's
 * `failOnWarning` decides whether it fails the run. Laravel's error handler
 * turns every warning into an ErrorException, which would end the test or the
 * Artisan command that met it (#1181). So that handler is stepped over for this
 * one call. A handler set on top of it, by a test or the application, is not.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class AdvisoryWarning
{
    private function __construct() {}

    public static function raise(string $message): void
    {
        $steppedOver = [];
        $handler = self::activeHandler();
        while ($handler instanceof Closure && self::isLaravels($handler)) {
            $steppedOver[] = $handler;
            restore_error_handler();
            $handler = self::activeHandler();
        }

        try {
            if ($steppedOver !== [] && $handler === null && defined('STDERR')) {
                // An Artisan command. Laravel turns display_errors off, so PHP
                // itself would drop the warning. A web request has no STDERR;
                // there PHP writes it to the error log.
                Diagnostics::stderr($message . "\n");
            } else {
                trigger_error($message, E_USER_WARNING);
            }
        } finally {
            foreach (array_reverse($steppedOver) as $laravels) {
                set_error_handler($laravels);
            }
        }
    }

    private static function activeHandler(): ?callable
    {
        $handler = set_error_handler(null);
        restore_error_handler();

        return $handler;
    }

    /** Laravel's bootstrapper installs a closure bound to itself. */
    private static function isLaravels(Closure $handler): bool
    {
        return (new ReflectionFunction($handler))->getClosureThis() instanceof HandleExceptions;
    }
}
