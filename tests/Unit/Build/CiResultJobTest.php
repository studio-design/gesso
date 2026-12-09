<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Build;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

use function array_keys;
use function array_values;
use function sort;

/**
 * The `main` ruleset requires only `CI result` from ci.yml. A job missing
 * from its `needs` could fail without blocking a merge.
 */
final class CiResultJobTest extends TestCase
{
    #[Test]
    public function ci_result_needs_every_other_job_and_always_runs(): void
    {
        $workflow = Yaml::parseFile(__DIR__ . '/../../../.github/workflows/ci.yml');
        $this->assertIsArray($workflow);
        $jobs = $workflow['jobs'] ?? null;
        $this->assertIsArray($jobs);
        $job = $jobs['ci-result'] ?? null;
        $this->assertIsArray($job);

        $this->assertSame('CI result', $job['name'] ?? null);
        $this->assertSame('always()', $job['if'] ?? null);

        unset($jobs['ci-result']);
        $expected = array_keys($jobs);
        $needs = $job['needs'] ?? null;
        $this->assertIsArray($needs);
        $needs = array_values($needs);
        sort($expected);
        sort($needs);
        $this->assertSame($expected, $needs, 'Add every ci.yml job to the needs of ci-result.');
    }
}
