<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const DIRECTORY_SEPARATOR;
use const PHP_INT_SIZE;
use const PHP_VERSION_ID;

use DateTime;
use DateTimeImmutable;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Coverage\CoverageSidecarWriter;
use Symfony\Component\Yaml\Yaml;
use Throwable;

use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function fileperms;
use function function_exists;
use function glob;
use function hash;
use function hash_file;
use function in_array;
use function ini_get;
use function is_array;
use function is_file;
use function posix_geteuid;
use function random_bytes;
use function rename;
use function rtrim;
use function scandir;
use function serialize;
use function strlen;
use function sys_get_temp_dir;
use function time;
use function unlink;
use function unserialize;

/**
 * Keeps decoded YAML documents on disk between processes (issue #1215):
 * parsing is most of the time a large YAML document takes to load.
 *
 * Off until an entry point that reads `gesso.php` turns it on, so
 * `spec.cache: false` holds wherever the file is read. Every failure means
 * that the document is decoded as it is without the cache.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class YamlDocumentCache
{
    /** Below this, checking the directory and writing the file slow down the first load measurably. */
    public const MIN_BYTES = 100 * 1024;

    private const MAX_AGE_SECONDS = 7 * 24 * 60 * 60;

    /** The directory of this cache, or null when it is off. */
    private static ?string $directory = null;

    /** Hash of everything but the document that decides the result. */
    private static ?string $decoder = null;

    private function __construct() {}

    public static function useConfig(GessoConfig $config): void
    {
        self::configure($config->bool('spec.cache'), $config->string('spec.cache_dir'));
    }

    /** @param null|string $parent `spec.cache_dir`; null for the system's temporary directory */
    public static function configure(bool $enabled, ?string $parent = null): void
    {
        self::$directory = null;
        if (!$enabled) {
            return;
        }
        $name = '/gesso-yaml';
        if (DIRECTORY_SEPARATOR !== '\\') {
            // Without the owner check, another user could prepare the directory.
            if (!function_exists('posix_geteuid')) {
                return;
            }
            $name .= '-' . posix_geteuid();
        }
        self::$directory = rtrim($parent ?? sys_get_temp_dir(), '/' . DIRECTORY_SEPARATOR) . $name;
    }

    /** Restore what {@see self::directory()} returned, in a child process. */
    public static function useDirectory(?string $directory): void
    {
        self::$directory = $directory;
    }

    public static function directory(): ?string
    {
        return self::$directory;
    }

    /** Where the decoded form of `$content` belongs, or null when it is not to be cached. */
    public static function fileFor(string $content): ?string
    {
        // Another precision would not give the same floats back.
        if (self::$directory === null || strlen($content) < self::MIN_BYTES || !in_array(ini_get('serialize_precision'), ['-1', '17'], true)) {
            return null;
        }

        try {
            // Silenced: a path outside open_basedir warns.
            $directory = @CoverageSidecarWriter::ensureDir(self::$directory);
        } catch (RuntimeException) {
            return null;
        }
        if (DIRECTORY_SEPARATOR !== '\\' && (fileperms($directory) & 0o077) !== 0) {
            return null;
        }

        return $directory . '/' . hash('xxh128', $content) . '-' . (self::$decoder ??= self::decoder());
    }

    /** @return null|array<string, mixed> */
    public static function read(string $file): ?array
    {
        $serialized = is_file($file) ? @file_get_contents($file) : false;
        if ($serialized === false) {
            return null;
        }

        try {
            // Every class that a decoded document can hold.
            $decoded = @unserialize($serialized, ['allowed_classes' => [stdClass::class, DateTimeImmutable::class, DateTime::class]]);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $decoded */
    public static function write(string $file, array $decoded): void
    {
        // Not glob(): the path may hold a character that is special in a pattern.
        foreach (@scandir(dirname($file)) ?: [] as $name) {
            $old = dirname($file) . '/' . $name;
            if (is_file($old) && (@filemtime($old) ?: time()) < time() - self::MAX_AGE_SECONDS) {
                @unlink($old);
            }
        }

        $temporary = $file . '.' . bin2hex(random_bytes(8));
        $serialized = serialize($decoded);
        if (@file_put_contents($temporary, $serialized) !== strlen($serialized) || !@rename($temporary, $file)) {
            @unlink($temporary);
        }
    }

    /**
     * Contents rather than versions: the version of a branch checkout stays
     * the same while its code changes.
     */
    private static function decoder(): string
    {
        $files = [
            __DIR__ . '/SpecDocumentDecoder.php',
            // The key names that decide what stays an object.
            __DIR__ . '/../Spec/OpenApiRefResolver.php',
            __DIR__ . '/../Validation/Support/ObjectConverter.php',
            ...glob(dirname((string) (new ReflectionClass(Yaml::class))->getFileName()) . '/*.php') ?: [],
        ];
        $key = PHP_VERSION_ID . ' ' . PHP_INT_SIZE;
        foreach ($files as $file) {
            $key .= ' ' . hash_file('xxh128', $file);
        }

        return hash('xxh128', $key);
    }
}
