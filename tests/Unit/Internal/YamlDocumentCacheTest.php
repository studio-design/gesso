<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;

use DateTimeInterface;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Internal\SpecDocumentDecoder;
use Studio\Gesso\Internal\YamlAvailability;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_diff;
use function array_fill;
use function array_map;
use function basename;
use function bin2hex;
use function chmod;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function glob;
use function in_array;
use function ini_set;
use function is_dir;
use function is_link;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rmdir;
use function scandir;
use function serialize;
use function sprintf;
use function str_repeat;
use function stream_get_contents;
use function substr;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function touch;
use function unlink;
use function var_export;

final class YamlDocumentCacheTest extends TestCase
{
    private const SMALL = "openapi: 3.1.0\ninfo: {title: t, version: '1'}\npaths: {}\n";
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/gesso-yaml-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o700);
        YamlDocumentCache::configure(true, $this->root);
    }

    protected function tearDown(): void
    {
        YamlDocumentCache::configure(false);
        YamlAvailability::reset();
        OpenApiSpecLoader::reset();
        self::remove($this->root);
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function provideThe_cached_document_equals_the_parsed_oneCases(): iterable
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../fixtures', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && in_array($file->getExtension(), ['yaml', 'yml'], true) && !in_array($file->getBasename(), ['malformed-yaml.yaml', 'non-array-root.yaml'], true)) {
                yield basename(dirname($file->getPathname())) . '/' . $file->getBasename() => [(string) file_get_contents($file->getPathname())];
            }
        }
        yield 'every kind of object and number' => [<<<'YAML'
            openapi: 3.1.0
            info: {title: t, version: '1'}
            paths: {}
            components:
              schemas:
                Empty: {}
                Pairs: {enum: {a: {at: 2024-01-02}, b: 2}}
                Numbers: {enum: [.nan, .inf, -.inf, -0.0, 0.30000000000000004, 12345678901234567890, 1.0]}
              links: [1, 2]
            YAML];
    }

    #[DataProvider('provideThe_cached_document_equals_the_parsed_oneCases')]
    #[Test]
    public function the_cached_document_equals_the_parsed_one(string $yaml): void
    {
        $yaml = self::large($yaml);
        $parsed = SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml');
        $this->assertDirectoryDoesNotExist((string) YamlDocumentCache::directory());

        $first = SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true);
        $files = $this->files();
        $this->assertCount(1, $files);
        $this->assertSame(serialize($parsed), (string) file_get_contents($files[0]));
        $second = YamlDocumentCache::read($files[0]);

        // serialize() compares types, NAN and nested objects, which assertEquals() does not.
        $this->assertSame(serialize($parsed), serialize($first));
        $this->assertSame(serialize($parsed), serialize($second));
    }

    #[Test]
    public function objects_come_back_as_their_own_class(): void
    {
        $yaml = self::large("openapi: 3.1.0\ncomponents: {schemas: {Empty: {}, Pairs: {enum: {a: {at: 2024-01-02}}}}}\n");
        SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true);
        $schemas = SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true)['components']['schemas'];

        $this->assertInstanceOf(stdClass::class, $schemas['Empty']);
        $this->assertInstanceOf(DateTimeInterface::class, $schemas['Pairs']['enum']->a->at);
    }

    #[Test]
    public function the_second_load_reads_the_file(): void
    {
        $yaml = self::large(self::SMALL);
        SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true);
        file_put_contents($this->files()[0], serialize(['openapi' => 'from the cache']));

        $this->assertSame(['openapi' => 'from the cache'], SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true));
    }

    #[Test]
    public function a_change_of_the_document_or_of_a_file_it_refers_to_is_seen(): void
    {
        $specs = $this->root . '/specs';
        mkdir($specs);
        $title = static fn(): mixed => OpenApiSpecLoader::load('api')['components']['schemas']['Pet']['title'];
        file_put_contents($specs . '/api.yaml', self::large(self::SMALL . "components: {schemas: {Pet: {\$ref: './pet.yaml'}}}\n"));
        foreach (['one', 'two'] as $value) {
            file_put_contents($specs . '/pet.yaml', self::large("title: {$value}\n"));
            OpenApiSpecLoader::reset();
            OpenApiSpecLoader::configure($specs);
            $this->assertSame($value, $title());
        }
        $this->assertCount(3, $this->files());

        file_put_contents($specs . '/api.yaml', self::large(self::SMALL . "components: {schemas: {Pet: {title: three}}}\n"));
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure($specs);
        $this->assertSame('three', $title());
    }

    #[Test]
    public function a_damaged_file_is_ignored_and_written_again(): void
    {
        $yaml = self::large(self::SMALL);
        $expected = SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true);
        [$file] = $this->files();
        $good = (string) file_get_contents($file);
        foreach (['', 'garbage', substr($good, 0, -5), serialize('a string')] as $bad) {
            file_put_contents($file, $bad);
            $this->assertSame(serialize($expected), serialize(SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true)));
            $this->assertSame($good, file_get_contents($file));
        }
    }

    #[Test]
    public function what_is_not_a_mapping_is_not_kept(): void
    {
        $malformed = self::large("openapi: [\n");
        foreach ([1, 2] as $_) {
            try {
                SpecDocumentDecoder::decodeYaml($malformed, 'spec.yaml', cache: true);
                $this->fail('expected InvalidOpenApiSpecException');
            } catch (InvalidOpenApiSpecException $e) {
                $this->assertSame(InvalidOpenApiSpecReason::MalformedYaml, $e->reason);
            }
        }
        $this->assertTrue(SpecDocumentDecoder::decodeYaml(self::large("true\n"), 'schema.yaml', reference: true, cache: true));
        $this->assertSame([], $this->files());
    }

    #[Test]
    public function a_cached_document_still_needs_the_yaml_library(): void
    {
        $yaml = self::large(self::SMALL);
        SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true);
        YamlAvailability::overrideForTesting(false);

        $this->expectException(InvalidOpenApiSpecException::class);
        SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true);
    }

    #[Test]
    public function only_a_large_document_that_the_caller_allows_is_kept(): void
    {
        SpecDocumentDecoder::decodeYaml(self::SMALL, 'spec.yaml', cache: true);
        SpecDocumentDecoder::decodeYaml(self::large(self::SMALL), 'https://example.test/spec.yaml');
        $this->assertSame([], $this->files());
        $this->assertDirectoryDoesNotExist((string) YamlDocumentCache::directory());
    }

    #[Test]
    public function a_precision_that_loses_digits_keeps_nothing(): void
    {
        $before = ini_set('serialize_precision', '5');

        try {
            $this->assertNull(YamlDocumentCache::fileFor(self::large(self::SMALL)));
        } finally {
            ini_set('serialize_precision', (string) $before);
        }
    }

    #[Test]
    public function a_directory_that_others_could_change_is_not_used(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Permissions and symbolic links are checked on POSIX systems.');
        }
        $yaml = self::large(self::SMALL);
        $directory = (string) YamlDocumentCache::directory();
        SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true);
        $this->assertSame(0o700, fileperms($directory) & 0o777);

        foreach ([0o770, 0o755, 0o750] as $mode) {
            chmod($directory, $mode);
            $this->assertNull(YamlDocumentCache::fileFor($yaml));
        }

        self::remove($directory);
        mkdir($this->root . '/elsewhere', 0o700);
        symlink($this->root . '/elsewhere', $directory);
        $this->assertNull(YamlDocumentCache::fileFor($yaml));
        $this->assertSame('3.1.0', SpecDocumentDecoder::decodeYaml($yaml, 'spec.yaml', cache: true)['openapi']);
    }

    #[Test]
    public function a_directory_that_cannot_be_created_means_no_cache(): void
    {
        file_put_contents($this->root . '/file', '');
        YamlDocumentCache::configure(true, $this->root . '/file');

        $this->assertSame('3.1.0', SpecDocumentDecoder::decodeYaml(self::large(self::SMALL), 'spec.yaml', cache: true)['openapi']);
    }

    #[Test]
    public function files_older_than_a_week_are_removed_when_one_is_written(): void
    {
        $directory = (string) YamlDocumentCache::directory();
        mkdir($directory, 0o700);
        touch($directory . '/old', time() - 8 * 86400);
        touch($directory . '/recent', time() - 6 * 86400);

        SpecDocumentDecoder::decodeYaml(self::large(self::SMALL), 'spec.yaml', cache: true);

        $names = array_map(basename(...), $this->files());
        $this->assertNotContains('old', $names);
        $this->assertContains('recent', $names);
        $this->assertCount(2, $names);
    }

    #[Test]
    public function a_directory_name_is_not_read_as_a_pattern(): void
    {
        mkdir($this->root . '/a', 0o700);
        YamlDocumentCache::configure(true, $this->root . '/a');
        $neighbour = (string) YamlDocumentCache::directory();
        mkdir($neighbour, 0o700);
        touch($neighbour . '/old', time() - 8 * 86400);

        YamlDocumentCache::configure(true, $this->root . '/[a]');
        SpecDocumentDecoder::decodeYaml(self::large(self::SMALL), 'spec.yaml', cache: true);

        $this->assertFileExists($neighbour . '/old');
    }

    #[Test]
    public function a_directory_outside_open_basedir_is_skipped_without_a_warning(): void
    {
        $code = sprintf(
            'set_error_handler(static function (int $n, string $m): bool { if ((error_reporting() & $n) !== 0) { echo $m; exit(1); } return true; }); require %s; Studio\Gesso\Internal\YamlDocumentCache::configure(true, %s); echo Studio\Gesso\Internal\YamlDocumentCache::fileFor(str_repeat("x", 200000)) ?? "none";',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export($this->root, true),
        );
        $process = proc_open([PHP_BINARY, '-d', 'open_basedir=' . dirname(__DIR__, 3), '-r', $code], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        proc_close($process);

        $this->assertSame('none', $output);
    }

    #[Test]
    public function processes_that_write_at_the_same_time_leave_one_good_file(): void
    {
        file_put_contents($this->root . '/api.yaml', self::large(self::SMALL));
        $code = sprintf(
            'require %s; Studio\Gesso\Internal\YamlDocumentCache::configure(true, %s); for ($i = 0; $i < 5; $i++) { Studio\Gesso\Internal\SpecDocumentDecoder::decodeYaml(file_get_contents(%s), "a", cache: true); foreach (glob(Studio\Gesso\Internal\YamlDocumentCache::directory() . "/*") as $f) { @unlink($f); } } Studio\Gesso\Internal\SpecDocumentDecoder::decodeYaml(file_get_contents(%s), "a", cache: true);',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export($this->root, true),
            var_export($this->root . '/api.yaml', true),
            var_export($this->root . '/api.yaml', true),
        );
        $processes = array_map(static fn(int $_): mixed => proc_open([PHP_BINARY, '-r', $code], [], $pipes), array_fill(0, 4, 0));
        foreach ($processes as $process) {
            $this->assertIsResource($process);
            $this->assertSame(0, proc_close($process));
        }

        $this->assertLessThanOrEqual(1, count($this->files()));
        $this->assertSame('3.1.0', SpecDocumentDecoder::decodeYaml((string) file_get_contents($this->root . '/api.yaml'), 'a', cache: true)['openapi']);
    }

    #[Test]
    public function the_configuration_moves_it_or_turns_it_off(): void
    {
        YamlDocumentCache::useConfig(GessoConfig::fromArray([], '/project'));
        $this->assertStringStartsWith(sys_get_temp_dir() . '/gesso-yaml', (string) YamlDocumentCache::directory());

        YamlDocumentCache::useConfig(GessoConfig::fromArray(['spec' => ['cache_dir' => 'var/cache']], '/project'));
        $this->assertStringStartsWith('/project/var/cache/gesso-yaml', (string) YamlDocumentCache::directory());

        YamlDocumentCache::useConfig(GessoConfig::fromArray(['spec' => ['cache' => false, 'cache_dir' => 'var/cache']], '/project'));
        $this->assertNull(YamlDocumentCache::directory());
    }

    /** The same document, long enough to be kept. */
    private static function large(string $yaml): string
    {
        return $yaml . "\n" . str_repeat('# ' . str_repeat('x', 97) . "\n", 1100);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $child) {
            self::remove($path . '/' . $child);
        }
        rmdir($path);
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob(YamlDocumentCache::directory() . '/*') ?: [];
    }
}
