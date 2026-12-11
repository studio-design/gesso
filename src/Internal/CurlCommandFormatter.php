<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use stdClass;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;

use function count;
use function escapeshellarg;
use function explode;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;
use function preg_match;
use function preg_replace;
use function rawurldecode;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function strtolower;
use function trim;

/**
 * Renders a one-line curl command that reproduces an HTTP request, with
 * sensitive header values redacted by default so the command stays safe to
 * print into CI logs and test failure output.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class CurlCommandFormatter
{
    public const REDACTED_PLACEHOLDER = '<redacted>';

    /**
     * Default for `validation.redact_names`: case-insensitive substrings of a
     * header, query, form, or body field name.
     */
    public const DEFAULT_REDACT_NAMES = [
        'authorization',
        'cookie',
        'api_key',
        'api-key',
        'apikey',
        'token',
        'secret',
        'password',
        'passwd',
    ];

    /** PHP server-var artifacts that always carry a decoded credential. */
    private const ALWAYS_SENSITIVE_NAMES = ['php-auth-user', 'php-auth-pw', 'php-auth-digest'];

    /**
     * @param array<string, mixed> $headers header name → scalar value or list of values
     * @param ?string $body raw request body; rendered only for JSON and urlencoded content types
     * @param ?string $cookies a `Cookie` header value sent with `-b`, already redacted by the caller
     */
    public static function format(
        string $method,
        string $uri,
        array $headers,
        ?string $body,
        ?string $contentType,
        bool $redact = true,
        ?string $cookies = null,
    ): string {
        if ($redact) {
            $uri = self::redactQueryValues(self::redactUserInfo($uri));
        }
        // OpenAPI 3.2 additionalOperations allow arbitrary custom method
        // strings, so anything beyond plain token characters must be quoted
        // or a crafted method becomes an injected shell command on paste.
        $safeMethod = preg_match('/^[A-Za-z0-9-]+$/', $method) === 1 ? $method : escapeshellarg($method);
        $command = sprintf('curl -X %s %s', $safeMethod, escapeshellarg($uri));

        foreach ($headers as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $single) {
                $rendered = $redact && self::isSensitiveName($name)
                    ? self::REDACTED_PLACEHOLDER
                    : (is_scalar($single) ? (string) $single : '');
                $command .= ' -H ' . escapeshellarg($name . ': ' . $rendered);
            }
        }
        if ($cookies !== null) {
            $command .= ' -b ' . escapeshellarg($cookies);
        }

        if ($body !== null && $body !== '' && $contentType !== null) {
            if (self::isJsonContentType($contentType)) {
                $command .= ' --data ' . escapeshellarg($body);
            } elseif (self::mime($contentType) === 'application/x-www-form-urlencoded') {
                // Form fields carry credentials as often as query strings do
                // (OAuth `client_secret`), so they get the same redaction.
                $command .= ' --data ' . escapeshellarg($redact ? self::redactPairs($body) : $body);
            }
        }

        return str_replace(["\r", "\n"], ' ', $command);
    }

    /**
     * Whether a header, query, form, or body field name contains one of the
     * `validation.redact_names` substrings. Shared with the schema-issue
     * `actual` excerpt.
     */
    public static function isSensitiveName(string $name): bool
    {
        $name = strtolower($name);
        if (in_array($name, self::ALWAYS_SENSITIVE_NAMES, true)) {
            return true;
        }
        foreach (ValidationPolicyDefaults::redactNames() as $needle) {
            if ($needle !== '' && str_contains($name, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A copy of name → value parameters with the value of every sensitive
     * name ({@see self::isSensitiveName()}) replaced by
     * {@see self::REDACTED_PLACEHOLDER}, looking into object properties and
     * list elements, so a credential inside a styled value (`filter=password,x`)
     * is redacted before serialization. A `null` value carries nothing and
     * stays `null`, so a field the request leaves out is not printed. The
     * input is not modified.
     *
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    public static function redactValues(array $values): array
    {
        $redacted = [];
        foreach ($values as $name => $value) {
            $redacted[$name] = is_string($name) && $value !== null && self::isSensitiveName($name)
                ? self::REDACTED_PLACEHOLDER
                : match (true) {
                    $value instanceof stdClass => (object) self::redactValues(get_object_vars($value)),
                    is_array($value) => self::redactValues($value),
                    default => $value,
                };
        }

        return $redacted;
    }

    /**
     * URL userinfo (`user:pass@host`) commonly carries credentials. The match
     * runs to the last `@` of the authority, as parse_url() does, so a raw `@`
     * inside a password cannot leave its tail behind.
     */
    private static function redactUserInfo(string $uri): string
    {
        // Fail closed: on a PCRE error, print no URI rather than a raw one.
        return preg_replace('~^((?:[a-z][a-z0-9+.-]*:)?//)[^/?#]*@~i', '$1' . self::REDACTED_PLACEHOLDER . '@', $uri)
            ?? self::REDACTED_PLACEHOLDER;
    }

    /**
     * OpenAPI supports `apiKey` security in query parameters, so query values
     * whose (URL-decoded) names match the sensitive-name pattern must not
     * reach CI logs either. Pair order and encoding of names are preserved;
     * valueless pairs have nothing to redact.
     */
    private static function redactQueryValues(string $uri): string
    {
        $split = explode('?', $uri, 2);
        if (!isset($split[1])) {
            return $uri;
        }

        return $split[0] . '?' . self::redactPairs($split[1]);
    }

    /**
     * Redact the values of `name=value` pairs (a query string or an
     * urlencoded body) whose decoded names look sensitive.
     */
    private static function redactPairs(string $encoded): string
    {
        $pairs = explode('&', $encoded);
        foreach ($pairs as $index => $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                continue;
            }
            if (self::isSensitiveName(rawurldecode($parts[0]))) {
                $pairs[$index] = $parts[0] . '=' . self::REDACTED_PLACEHOLDER;
            }
        }

        return implode('&', $pairs);
    }

    private static function isJsonContentType(string $contentType): bool
    {
        $mime = self::mime($contentType);

        return $mime === 'application/json' || str_ends_with($mime, '+json');
    }

    private static function mime(string $contentType): string
    {
        return strtolower(trim(explode(';', $contentType, 2)[0]));
    }
}
