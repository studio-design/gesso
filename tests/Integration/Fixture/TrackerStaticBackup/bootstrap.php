<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\TrackerStaticBackup;

use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\Deprecations;

use function class_exists;
use function dirname;
use function getenv;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// "already loaded": both classes are loaded before PHPUnit takes the first
// static snapshot. The extension loads the tracker at boot either way.
if (getenv('GESSO_TRACKER_CASE_LOAD') === 'already-loaded') {
    class_exists(OpenApiCoverageTracker::class);
    class_exists(Deprecations::class);
}
