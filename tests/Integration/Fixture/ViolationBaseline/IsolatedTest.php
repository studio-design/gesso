<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Tests\Integration\ViolationBaselineIsolationIntegrationTest;

/**
 * {@see ShardATest}'s violation in a test that opts into process isolation
 * and catches the assertion failure, run by
 * {@see ViolationBaselineIsolationIntegrationTest} (issue #858).
 */
final class IsolatedTest extends TestCase
{
    use CatchesTheScalarBodyViolation;

    #[Test]
    #[RunInSeparateProcess]
    public function scalar_body_violates_the_contract(): void
    {
        $this->assertTheScalarBodyViolationIsCaught();
    }
}
