<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const JSON_THROW_ON_ERROR;
use const PATHINFO_DIRNAME;
use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;

use Closure;
use JsonException;
use RuntimeException;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Throwable;

use function array_keys;
use function array_map;
use function file_get_contents;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function is_int;
use function is_readable;
use function json_decode;
use function pathinfo;
use function realpath;
use function sprintf;

/**
 * Input documents the `gesso` subcommands read:
 * an OpenAPI entry document resolved through the runtime loader, and one
 * spec's entry in a `schema_version: 3` coverage JSON.
 *
 * @internal CLI implementation detail.
 */
final class CliDocuments
{
    private function __construct() {}

    /**
     * Resolve the document through the runtime loader so the command sees the
     * same `$ref`-resolved tree the validators enforce.
     *
     * @param string $path absolute path
     * @param string $inputPath the path as the user typed it, for messages
     *
     * @return array<string, mixed>
     */
    public static function loadSpec(string $path, string $inputPath): array
    {
        return self::withSpec($path, $inputPath, [], static fn(string $name, array $spec): array => $spec);
    }

    /**
     * Run `$work` while the runtime loader serves the document under its
     * file name, as the validators see it, then restore the caller's loader.
     *
     * @template T
     *
     * @param string $path absolute path
     * @param string $inputPath the path as the user typed it, for messages
     * @param list<string> $stripPrefixes `spec.strip_prefixes`, for request path matching
     * @param Closure(string, array<string, mixed>): T $work receives the spec name and the loaded document
     *
     * @return T
     */
    public static function withSpec(string $path, string $inputPath, array $stripPrefixes, Closure $work): mixed
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(FailureCatalogue::tag('GSO011') . " Spec is not a readable file: {$inputPath}");
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        if (!in_array($extension, ['json', 'yaml', 'yml'], true)) {
            throw new RuntimeException(FailureCatalogue::tag('GSO011') . " Unsupported spec extension: .{$extension} ({$inputPath})");
        }

        $directory = pathinfo($path, PATHINFO_DIRNAME);
        $name = pathinfo($path, PATHINFO_FILENAME);
        $shadowing = self::shadowingEntry($directory, $name, $path);
        if ($shadowing !== null) {
            throw new RuntimeException(sprintf(
                FailureCatalogue::tag('GSO011') . ' The runtime loader selects %s before the requested %s. '
                . 'Remove or rename the shadowing entry document.',
                $shadowing,
                $inputPath,
            ));
        }

        // The loader caches by spec name, so two documents sharing a
        // filename (the common `openapi.json` case) would otherwise
        // collide on the second load().
        return OpenApiSpecLoader::using(static function () use ($directory, $name, $inputPath, $stripPrefixes, $work): mixed {
            try {
                OpenApiSpecLoader::configure($directory, $stripPrefixes);
                $spec = OpenApiSpecLoader::load($name);
            } catch (Throwable $e) {
                throw new RuntimeException(FailureCatalogue::tag('GSO011') . " Cannot load {$inputPath}: " . $e->getMessage(), previous: $e);
            }

            return $work($name, $spec);
        }, clearYamlOverride: true);
    }

    /**
     * The entry document the runtime loader would select for `$name` under
     * `$directory` when that is not `$path` itself. The loader resolves a *name*,
     * searching .json before .yaml before .yml, so `openapi.yaml` next to an
     * `openapi.json` silently loses to it. Null when `$path` is what the loader picks.
     */
    public static function shadowingEntry(string $directory, string $name, string $path): ?string
    {
        foreach (['json', 'yaml', 'yml'] as $extension) {
            $candidate = $directory . '/' . $name . '.' . $extension;
            if (!is_file($candidate)) {
                continue;
            }

            return realpath($candidate) !== realpath($path) ? $candidate : null;
        }

        return null;
    }

    /**
     * Read one spec's entry out of a coverage document.
     *
     * @param string $path absolute path
     * @param string $inputPath the path as the user typed it, for messages
     *
     * @return array<string, mixed>
     */
    public static function loadCoverageSpec(string $path, string $inputPath, string $specName): array
    {
        return self::coverageSpec(self::loadCoverage($path, $inputPath), $specName);
    }

    /**
     * Read a coverage document whose `schema_version` this Gesso writes.
     *
     * @param string $path absolute path
     * @param string $inputPath the path as the user typed it, for messages
     *
     * @return array<array-key, mixed>
     */
    public static function loadCoverage(string $path, string $inputPath): array
    {
        $raw = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new RuntimeException(FailureCatalogue::tag('GSO010') . " Coverage file is not a readable file: {$inputPath}");
        }

        try {
            $document = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(FailureCatalogue::tag('GSO010') . " Coverage file is not valid JSON: {$inputPath}", previous: $e);
        }
        if (!is_array($document)) {
            throw new RuntimeException(FailureCatalogue::tag('GSO010') . " Coverage file must decode to a JSON object: {$inputPath}");
        }

        $version = $document['schema_version'] ?? null;
        if (!is_int($version) || $version !== JsonCoverageRenderer::SCHEMA_VERSION) {
            throw new RuntimeException(sprintf(
                FailureCatalogue::tag('GSO010') . ' Unsupported coverage schema_version in %s: expected %d.',
                $inputPath,
                JsonCoverageRenderer::SCHEMA_VERSION,
            ));
        }

        return $document;
    }

    /**
     * @param array<array-key, mixed> $document
     *
     * @return array<string, mixed>
     */
    public static function coverageSpec(array $document, string $specName): array
    {
        $specs = is_array($document['specs'] ?? null) ? $document['specs'] : [];
        $spec = $specs[$specName] ?? null;
        if (!is_array($spec)) {
            $available = array_map(static fn(mixed $name): string => (string) $name, array_keys($specs));

            throw new RuntimeException(sprintf(
                'Coverage document has no spec named "%s". Available: %s. Use --spec-name to select one.',
                $specName,
                $available === [] ? '(none)' : implode(', ', $available),
            ));
        }

        /** @var array<string, mixed> $spec */
        return $spec;
    }
}
