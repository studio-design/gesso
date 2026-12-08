<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\LoaderStaticBackup;

use const JSON_THROW_ON_ERROR;

use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\BackupStaticProperties;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Integration\OpenApiSpecLoaderStaticBackupTest;
use Throwable;

use function array_map;
use function basename;
use function class_exists;
use function file_put_contents;
use function getenv;
use function is_object;
use function is_string;
use function json_encode;
use function str_starts_with;
use function unlink;

/**
 * Two consecutive tests under static backup, run by
 * {@see OpenApiSpecLoaderStaticBackupTest}: the first configures and loads,
 * the second writes what the loader holds to `state.json`.
 */
#[BackupStaticProperties(true)]
final class LoaderStateTest extends TestCase
{
    /** Configure base path `<dir>/<label>` with prefix `/<label>` and, unless the case says `none`, a remote-ref client labelled `<label>`. */
    public static function configureLoader(string $label): void
    {
        $client = match (getenv('GESSO_LOADER_CASE_CLIENT')) {
            'serializable' => new LabelledHttpClient($label),
            'closure' => new LabelledHttpClient($label, static fn(): null => null),
            default => null,
        };
        OpenApiSpecLoader::configure(
            self::dir() . '/' . $label,
            ['/' . $label],
            $client,
            $client === null ? null : new HttpFactory(),
            allowRemoteRefs: $client !== null,
            allowedRemoteRefHosts: $client === null ? [] : [$label . '.test'],
        );
    }

    #[Test]
    public function a_test_configures_and_loads(): void
    {
        $GLOBALS['gesso_loader_loaded_before_first_test'] = class_exists(OpenApiSpecLoader::class, false);
        self::configureLoader('test1');
        $this->assertSame('test1', OpenApiSpecLoader::load('svc')['info']['title']);
        // Only the cache can still answer for `svc` under `test1` now.
        unlink(self::dir() . '/test1/svc.json');
    }

    #[Test]
    #[Depends('a_test_configures_and_loads')]
    public function the_next_test_reports_the_loader_state(): void
    {
        $describe = static fn(mixed $value): mixed => match (true) {
            $value instanceof LabelledHttpClient => 'client ' . $value->label,
            is_object($value) => (new ReflectionClass($value))->getShortName(),
            is_string($value) && str_starts_with($value, self::dir()) => basename($value),
            default => $value,
        };
        $configuration = OpenApiSpecLoader::exportConfiguration();

        try {
            $load = OpenApiSpecLoader::load('svc')['info']['title'];
        } catch (Throwable $e) {
            $load = (new ReflectionClass($e))->getShortName();
        }

        file_put_contents(self::dir() . '/state.json', json_encode([
            'loaded before the first test' => $GLOBALS['gesso_loader_loaded_before_first_test'],
            'configuration' => $configuration === null ? null : array_map($describe, $configuration),
            'strip prefixes' => OpenApiSpecLoader::getStripPrefixes(),
            'load svc' => $load,
        ], JSON_THROW_ON_ERROR));
        $this->addToAssertionCount(1);
    }

    private static function dir(): string
    {
        return (string) getenv('GESSO_LOADER_CASE_DIR');
    }
}
