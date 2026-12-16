<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\DeprecationStaticBackup;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\Deprecations;
use Studio\Gesso\Tests\Integration\DeprecationStaticBackupTest;

/**
 * Run by {@see DeprecationStaticBackupTest} with
 * `backupStaticProperties="true"`: each test raises a notice of its own.
 */
final class NoticeInEachTest extends TestCase
{
    #[Test]
    public function the_first_test_raises_a_notice(): void
    {
        Deprecations::notice('fixture.first', 'The first fixture surface', 'nothing', '3.0');
        $this->assertSame(['fixture.first' => 1], Deprecations::counts());
    }

    #[Test]
    #[Depends('the_first_test_raises_a_notice')]
    public function the_next_test_still_sees_it(): void
    {
        Deprecations::notice('fixture.second', 'The second fixture surface', 'nothing', '3.0');
        $this->assertSame(['fixture.first' => 1, 'fixture.second' => 1], Deprecations::counts());
    }
}
