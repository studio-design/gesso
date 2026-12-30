<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function dirname;
use function php_strip_whitespace;
use function preg_match;

final class AdvisoryWarningTest extends TestCase
{
    #[Test]
    public function nothing_else_in_the_sources_raises_a_warning(): void
    {
        $offenders = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src')) as $file) {
            if ($file->getExtension() === 'php' &&
                $file->getFilename() !== 'AdvisoryWarning.php' &&
                preg_match('/\btrigger_error\([^;]*\bE_USER_WARNING\b/', php_strip_whitespace($file->getPathname())) === 1) {
                $offenders[] = $file->getFilename();
            }
        }

        $this->assertSame([], $offenders, 'Use AdvisoryWarning::raise(); a plain warning throws in a Laravel application.');
    }
}
