<?php

declare(strict_types=1);

namespace Studio\Gesso\PHPUnit;

use PHPUnit\Runner\Extension\ChildProcessExtension;
use PHPUnit\Runner\Extension\Extension;

use function interface_exists;

// Issue #865: PHPUnit 13.4 bootstraps an extension in a process-isolated
// test's child process only when it implements ChildProcessExtension, which
// older PHPUnit versions do not have. Declaring the interface per version
// keeps one extension class for the whole support matrix.
if (interface_exists(ChildProcessExtension::class)) {
    /**
     * @internal Not part of the package's public API. Do not use from user code.
     */
    interface ChildProcessHook extends ChildProcessExtension {}
} else {
    /**
     * @internal Not part of the package's public API. Do not use from user code.
     */
    interface ChildProcessHook extends Extension {}
}
