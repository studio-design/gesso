<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\ViolationBaseline;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Tests\Integration\ViolationBaselineIsolationIntegrationTest;

/**
 * A process-isolated test that never touches Gesso, run by
 * {@see ViolationBaselineIsolationIntegrationTest} (issue #865).
 */
final class IsolatedWithoutGessoTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    public function does_not_use_gesso(): void
    {
        $this->assertSame(2, 1 + 1);
    }
}
