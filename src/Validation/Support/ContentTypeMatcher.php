<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use function count;
use function explode;
use function is_array;
use function is_string;
use function sort;
use function str_ends_with;
use function str_replace;
use function strstr;
use function strtolower;
use function trim;

/**
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class ContentTypeMatcher
{
    /** JSON decoding policy shared by request and response adapters. */
    public static function isJsonOrUnspecified(?string $contentType): bool
    {
        $normalized = self::normalizeMediaType($contentType ?? '');

        return $normalized === '' || self::isJsonContentType($normalized);
    }

    /**
     * Find the first JSON-compatible content type key in the spec's `content`
     * map, for a message whose Content-Type is unknown.
     * {@see findContentTypeKey()} answers for a known one.
     *
     * Resolution priority (most-specific first):
     *   1. Literal `application/json` or any `+json` structured-syntax suffix (RFC 6838)
     *   2. `application/*` — the only range that can plausibly carry JSON
     *
     * `*&#47;*` and other `<type>/*` ranges (`text/*`, `image/*`, `multipart/*`)
     * are intentionally NOT returned: they cover non-JSON media types, and
     * nothing says that this message is JSON.
     *
     * Matching is case-insensitive and ignores media-type parameters.
     *
     * @param array<string, mixed> $content
     */
    public static function findJsonContentType(array $content): ?string
    {
        foreach ($content as $contentType => $_mediaType) {
            if (self::isJsonContentType(self::normalizeMediaType((string) $contentType))) {
                return (string) $contentType;
            }
        }

        return self::findKey('application/*', $content, '');
    }

    /**
     * Every JSON-compatible content type key in the spec's `content` map, in
     * declaration order: the multi-key counterpart of
     * {@see findJsonContentType()}. Falls back to `[application/*]` only when
     * no literal JSON key exists. Media-type parameters on a key are ignored
     * for matching; the key is returned verbatim.
     *
     * @param array<array-key, mixed> $content
     *
     * @return list<string>
     */
    public static function findJsonContentTypes(array $content): array
    {
        $contentTypes = [];
        foreach ($content as $contentType => $_mediaType) {
            if (is_string($contentType) && self::isJsonContentType(self::normalizeMediaType($contentType))) {
                $contentTypes[] = $contentType;
            }
        }
        if ($contentTypes !== []) {
            return $contentTypes;
        }

        foreach ($content as $contentType => $_mediaType) {
            if (is_string($contentType) && self::normalizeMediaType($contentType) === 'application/*') {
                return [$contentType];
            }
        }

        return [];
    }

    /**
     * The keys of a response that an SDK decodes as JSON, each with the
     * Content-Type that selects it (null for the resolver's own choice).
     *
     * {@see findJsonContentTypes()}, or `*&#47;*` when there is none: a generator
     * writes it for a handler that names no media type (issue #1230). A
     * binary one is a download, which no SDK decodes.
     *
     * @param array<array-key, mixed> $content
     *
     * @return array<string, ?string>
     */
    public static function decodableContentTypes(array $content): array
    {
        $contentTypes = [];
        foreach (self::findJsonContentTypes($content) as $contentType) {
            $contentTypes[$contentType] = self::normalizeMediaType($contentType) === 'application/*' ? null : $contentType;
        }
        $wildcard = $contentTypes === [] ? self::findContentTypeKey('application/json', $content) : null;
        if ($wildcard !== null) {
            // Not an array for a recursive or boolean schema.
            $schema = is_array($content[$wildcard]) ? $content[$wildcard]['schema'] ?? null : null;
            if (!is_array($schema) || ($schema['format'] ?? null) !== 'binary') {
                $contentTypes[$wildcard] = 'application/json';
            }
        }

        return $contentTypes;
    }

    /**
     * Extract the media type portion before any parameters (e.g. charset),
     * and return it lower-cased.
     *
     * Example: "text/html; charset=utf-8" → "text/html"
     */
    public static function normalizeMediaType(string $contentType): string
    {
        $mediaType = strstr($contentType, ';', true);

        return strtolower(trim($mediaType !== false ? $mediaType : $contentType));
    }

    /**
     * Return the spec key (as the spec author spelled it) that matches the
     * given Content-Type, or null when none does. Used by coverage tracking to surface the
     * spec's literal media-type keys (which may mix casings, e.g. petstore
     * declares both `Application/Problem+JSON` and `application/problem+json`).
     *
     * Resolution priority (most-specific first):
     *   1. The same media type; between keys that differ only in their
     *      parameters, see {@see findKey()}
     *   2. `<type>/*` range matching `<type>/<subtype>` (e.g. `application/*`)
     *   3. `*&#47;*` full wildcard
     *
     * @param string $wireType the message's Content-Type, parameters included
     * @param array<string, mixed> $content
     */
    public static function findContentTypeKey(string $wireType, array $content): ?string
    {
        $mediaType = self::normalizeMediaType($wireType);
        $type = self::primaryType($mediaType);

        return self::findKey($mediaType, $content, $wireType)
            ?? ($type === null ? null : self::findKey($type . '/*', $content, $wireType))
            ?? self::findKey('*/*', $content, $wireType);
    }

    /**
     * True for "application/json" or any "+json" structured syntax suffix (RFC 6838).
     * Expects a lower-cased media type without parameters.
     *
     * This is intentionally a literal check — wildcards are NOT JSON. The
     * actual response/request Content-Type passed by the caller is always a
     * concrete media type, so a wildcard here would be a category error.
     */
    public static function isJsonContentType(string $lowerContentType): bool
    {
        return $lowerContentType === 'application/json' || str_ends_with($lowerContentType, '+json');
    }

    /**
     * The key for a media type or range. Several keys may name the same one
     * with other parameters (`application/json; version=2`): the key whose
     * parameters equal those of the message wins, then the first.
     *
     * @param array<array-key, mixed> $content
     */
    private static function findKey(string $mediaType, array $content, string $wireType): ?string
    {
        // The usual case, on the path of every validated message: spelled alike.
        if ($wireType === $mediaType && isset($content[$wireType])) {
            return $wireType;
        }

        $keys = [];
        foreach ($content as $key => $_mediaType) {
            $key = (string) $key;
            if ($key === $mediaType || self::normalizeMediaType($key) === $mediaType) {
                $keys[] = $key;
            }
        }
        if (count($keys) > 1) {
            $parameters = self::parameters($wireType);
            foreach ($keys as $key) {
                if (self::parameters($key) === $parameters) {
                    return $key;
                }
            }
        }

        return $keys[0] ?? null;
    }

    /**
     * The parameters in a comparable form: neither their order, their case nor
     * optional quotes tell two media types apart here.
     *
     * @return list<string>
     */
    private static function parameters(string $contentType): array
    {
        $parameters = strstr($contentType, ';');
        if ($parameters === false) {
            return [];
        }

        $list = [];
        foreach (explode(';', strtolower(str_replace('"', '', $parameters))) as $parameter) {
            $parameter = trim($parameter);
            if ($parameter !== '') {
                $list[] = $parameter;
            }
        }
        sort($list);

        return $list;
    }

    /**
     * Extract the type half ("application" from "application/json"), or null
     * if the input is malformed (no slash, empty type half, etc.).
     */
    private static function primaryType(string $normalized): ?string
    {
        $parts = explode('/', $normalized, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[0] === '*') {
            return null;
        }

        return $parts[0];
    }
}
