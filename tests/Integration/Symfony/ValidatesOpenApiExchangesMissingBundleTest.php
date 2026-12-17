<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony;

use const PHP_BINARY;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\AgentEnvironment;
use Symfony\Component\Filesystem\Filesystem;

use function dirname;
use function file_put_contents;
use function getenv;
use function is_resource;
use function mkdir;
use function proc_close;
use function proc_open;
use function sprintf;
use function stream_get_contents;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;

/**
 * The missing-bundle failure is reported in a child PHPUnit run, because the
 * point is what the runner does after it: every after hook still runs, so
 * the next test is not caught by a leftover kernel.
 */
final class ValidatesOpenApiExchangesMissingBundleTest extends TestCase
{
    #[Test]
    public function a_missing_bundle_fails_its_test_without_breaking_the_next_one(): void
    {
        $output = $this->runScenarios(['MissingBundleScenario']);

        $this->assertStringContainsString('Tests: 3', $output);
        $this->assertStringContainsString('Failures: 2', $output);
        $this->assertStringNotContainsString('Errors:', $output);
        $this->assertSame(2, substr_count($output, 'GessoBundle is not registered'));
        $this->assertStringNotContainsString('the_next_test_boots_normally', $output);
    }

    #[Test]
    public function a_throwing_tear_down_does_not_leak_validation_into_the_next_test(): void
    {
        $output = $this->runScenarios(['ThrowingTearDownScenario', 'UnvalidatedScenario']);

        $this->assertStringContainsString('Tests: 2', $output);
        $this->assertStringContainsString('Errors: 1', $output);
        $this->assertStringContainsString('user tearDown failed', $output);
        $this->assertStringNotContainsString('Failures:', $output);
    }

    /** @param list<string> $scenarios Fixture classes, run in this order */
    private function runScenarios(array $scenarios): string
    {
        $root = dirname(__DIR__, 3);
        $dir = sys_get_temp_dir() . '/gesso-exchange-scenario-' . uniqid();
        mkdir($dir);

        try {
            $files = '';
            foreach ($scenarios as $scenario) {
                $files .= sprintf('<file>%s/tests/Integration/Symfony/Fixture/%s.php</file>', $root, $scenario);
            }
            file_put_contents($dir . '/phpunit.xml', sprintf(
                '<?xml version="1.0" encoding="UTF-8"?>'
                . '<phpunit bootstrap="%s/vendor/autoload.php" cacheDirectory="%s/.phpunit.cache" colors="false">'
                . '<testsuites><testsuite name="scenario">%s</testsuite></testsuites>'
                . '</phpunit>',
                $root,
                $dir,
                $files,
            ));

            return $this->phpunit($root, $dir . '/phpunit.xml');
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    private function phpunit(string $root, string $config): string
    {
        $env = getenv();
        foreach (AgentEnvironment::ENV_VARS as $name) {
            unset($env[$name]);
        }
        $process = proc_open(
            [PHP_BINARY, 'vendor/bin/phpunit', '-c', $config],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        $this->assertTrue(is_resource($process));
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        proc_close($process);

        return $output;
    }
}
