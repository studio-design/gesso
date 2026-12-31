<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function getenv;

final class BootstrapIsolationTest extends TestCase
{
    #[Test]
    public function suite_is_isolated_from_the_runner_step_summary(): void
    {
        // tests/bootstrap.php drops the inherited GITHUB_STEP_SUMMARY so
        // fixture coverage reports cannot fill the CI job summary. Tests
        // that cover the summary itself pass an explicit temporary path.
        $this->assertFalse(getenv('GITHUB_STEP_SUMMARY'));
        $this->assertArrayNotHasKey('GITHUB_STEP_SUMMARY', $_ENV);
        $this->assertArrayNotHasKey('GITHUB_STEP_SUMMARY', $_SERVER);
    }
}
