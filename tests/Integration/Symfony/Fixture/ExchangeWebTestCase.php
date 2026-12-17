<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony\Fixture;

use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Internal\Symfony\ExchangeListener;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

use function dirname;
use function is_bool;
use function is_string;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Boots {@see ExchangeKernel}; pass `project` (a directory under
 * tests/fixtures/symfony-auto-validate/) and `bundle` to createClient().
 */
abstract class ExchangeWebTestCase extends WebTestCase
{
    private static string $varDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        self::$varDir = sys_get_temp_dir() . '/gesso-symfony-exchange-' . uniqid();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(dirname(__DIR__, 3) . '/fixtures/specs');
        OpenApiCoverageTracker::current()->resetOn();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove(self::$varDir);
        ExchangeKernel::$respond = null;
        ExchangeListener::reset();
        Diagnostics::overrideStderrForTesting(null);
        OpenApiSpecLoader::reset();
        OpenApiCoverageTracker::current()->resetOn();
    }

    /** @param array<array-key, mixed> $options */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $project = $options['project'] ?? 'both';
        $bundle = $options['bundle'] ?? true;

        return new ExchangeKernel(is_string($project) ? $project : 'both', self::$varDir, is_bool($bundle) ? $bundle : true);
    }
}
