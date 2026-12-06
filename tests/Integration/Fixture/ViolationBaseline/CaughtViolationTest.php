<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Tests\Integration\ViolationBaselineIsolationIntegrationTest;

/**
 * {@see IsolatedTest} without the attribute, isolated by the suite-wide
 * `processIsolation="true"` of {@see ViolationBaselineIsolationIntegrationTest}.
 */
final class CaughtViolationTest extends TestCase
{
    use CatchesTheScalarBodyViolation;

    #[Test]
    public function scalar_body_violates_the_contract(): void
    {
        $this->assertTheScalarBodyViolationIsCaught();
    }
}
