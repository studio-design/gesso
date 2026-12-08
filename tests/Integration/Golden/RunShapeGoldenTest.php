<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Golden;

use PHPUnit\Framework\Attributes\Test;

/**
 * Today's output for each way a suite is run (#902). The merge case records
 * that `coverage:merge` drops the strict-required `unwalkable` NOTE the
 * sequential run prints (F1, fixed by #888).
 */
final class RunShapeGoldenTest extends GoldenOutputTestCase
{
    #[Test]
    public function sequential(): void
    {
        $this->phpunit();
        $this->assertGolden('run-shape/sequential');
    }

    #[Test]
    public function sequential_under_a_coding_agent(): void
    {
        $this->phpunit(env: ['AI_AGENT' => 'golden']);
        $this->assertGolden('run-shape/sequential-agent');
    }

    #[Test]
    public function two_workers_and_merge(): void
    {
        $this->phpunit(['--testsuite', 'A'], ['GESSO_SIDECAR_TOKEN' => 'a']);
        $this->phpunit(['--testsuite', 'B'], ['GESSO_SIDECAR_TOKEN' => 'b']);
        $this->assertNoReportsWritten();
        $this->gesso(['coverage:merge', '--expect-sidecars=2']);
        $this->assertGolden('run-shape/two-workers-merge');
    }

    #[Test]
    public function two_workers_and_merge_under_a_coding_agent(): void
    {
        $this->phpunit(['--testsuite', 'A'], ['GESSO_SIDECAR_TOKEN' => 'a', 'AI_AGENT' => 'golden']);
        $this->phpunit(['--testsuite', 'B'], ['GESSO_SIDECAR_TOKEN' => 'b', 'AI_AGENT' => 'golden']);
        $this->assertNoReportsWritten();
        $this->gesso(['coverage:merge', '--expect-sidecars=2'], ['AI_AGENT' => 'golden']);
        $this->assertGolden('run-shape/two-workers-merge-agent');
    }

    #[Test]
    public function filtered(): void
    {
        $this->phpunit(['--filter', 'lists_pets']);
        $this->assertGolden('run-shape/filter');
    }

    #[Test]
    public function filtered_under_a_coding_agent(): void
    {
        $this->phpunit(['--filter', 'lists_pets'], ['AI_AGENT' => 'golden']);
        $this->assertGolden('run-shape/filter-agent');
    }
}
