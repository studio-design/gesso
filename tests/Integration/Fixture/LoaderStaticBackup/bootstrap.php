<?php

declare(strict_types=1);

use Studio\Gesso\Tests\Integration\Fixture\LoaderStaticBackup\LoaderStateTest;

require \dirname(__DIR__, 4) . '/vendor/autoload.php';

// "already loaded": the loader class is loaded and configured before
// PHPUnit takes the first static snapshot.
if (\getenv('GESSO_LOADER_CASE_LOAD') === 'already-loaded') {
    LoaderStateTest::configureLoader('bootstrap');
}
