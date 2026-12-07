<?php

declare(strict_types=1);

namespace Studio\Gesso\PHPUnit;

use RuntimeException;

/**
 * Thrown by a failing gate under PHPUnit's JSON output once the process exit
 * is deferred to shutdown, to stop the remaining gate work as `exit()` would.
 *
 * @internal Caught by {@see CoverageReportSubscriber::notify()}; never leaves it.
 */
final class DeferredGateExit extends RuntimeException {}
