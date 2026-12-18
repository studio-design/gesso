<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Closure;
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
use function strlen;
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
    public const MAX_COMMAND_BYTES = 4096;
    public const OMITTED = '[omitted because the request is too large or unavailable]';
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
        int $maxBytes = self::MAX_COMMAND_BYTES,
    ): string {
        // Bound inputs before splitting, redacting or quoting. Quoting can
        // expand a short value, so also check the complete command in stages.
        if (strlen($method) > $maxBytes || strlen($uri) > $maxBytes || strlen($cookies ?? '') > $maxBytes || strlen($contentType ?? '') > $maxBytes) {
            return self::OMITTED;
        }
        if ($redact) {
            $uri = self::redactQueryValues(self::redactUserInfo($uri));
        }
        // OpenAPI 3.2 additionalOperations allow arbitrary custom method
        // strings, so anything beyond plain token characters must be quoted
        // or a crafted method becomes an injected shell command on paste.
        $safeMethod = preg_match('/^[A-Za-z0-9-]+$/', $method) === 1 ? $method : escapeshellarg($method);
        $command = sprintf('curl -X %s %s', $safeMethod, escapeshellarg($uri));

        foreach ($headers as $name => $value) {
            if (strlen((string) $name) > $maxBytes) {
                return self::OMITTED;
            }
            foreach (is_array($value) ? $value : [$value] as $single) {
                $rendered = $redact && self::isSensitiveName($name)
                    ? self::REDACTED_PLACEHOLDER
                    : (is_scalar($single) ? (string) $single : '');
                if (strlen($rendered) > $maxBytes) {
                    return self::OMITTED;
                }
                $command .= ' -H ' . escapeshellarg($name . ': ' . $rendered);
                if (strlen($command) > $maxBytes) {
                    return self::OMITTED;
                }
            }
        }
        if ($cookies !== null) {
            $command .= ' -b ' . escapeshellarg($cookies);
        }

        if ($body !== null && $body !== '' && self::rendersBody($contentType)) {
            if (strlen($body) > $maxBytes) {
                return self::OMITTED;
            }
            // Form fields can carry credentials such as OAuth client_secret.
            if ($redact && self::mime((string) $contentType) === 'application/x-www-form-urlencoded') {
                $body = self::redactPairs($body);
            }
            $command .= ' --data ' . escapeshellarg($body);
        }

        if (strlen($command) > $maxBytes) {
            return self::OMITTED;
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
     * @param null|Closure(string): bool $isSensitive replaces {@see self::isSensitiveName()}
     *
     * @return array<array-key, mixed>
     */
    public static function redactValues(array $values, ?Closure $isSensitive = null): array
    {
        $isSensitive ??= self::isSensitiveName(...);
        $redacted = [];
        foreach ($values as $name => $value) {
            $redacted[$name] = is_string($name) && $value !== null && $isSensitive($name)
                ? self::REDACTED_PLACEHOLDER
                : match (true) {
                    $value instanceof stdClass => (object) self::redactValues(get_object_vars($value), $isSensitive),
                    is_array($value) => self::redactValues($value, $isSensitive),
                    default => $value,
                };
        }

        return $redacted;
    }

    public static function rendersBody(?string $contentType): bool
    {
        $mime = self::mime($contentType ?? '');

        return $mime === 'application/json' || str_ends_with($mime, '+json') || $mime === 'application/x-www-form-urlencoded';
    }

    /**
     * Redact the values of `name=value` pairs (a query string or an
     * urlencoded body) whose decoded names look sensitive.
     *
     * @param null|Closure(string): bool $isSensitive replaces {@see self::isSensitiveName()}
     */
    public static function redactPairs(string $encoded, ?Closure $isSensitive = null): string
    {
        $isSensitive ??= self::isSensitiveName(...);
        $pairs = explode('&', $encoded);
        foreach ($pairs as $index => $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                continue;
            }
            if ($isSensitive(rawurldecode($parts[0]))) {
                $pairs[$index] = $parts[0] . '=' . self::REDACTED_PLACEHOLDER;
            }
        }

        return implode('&', $pairs);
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

    private static function mime(string $contentType): string
    {
        return strtolower(trim(explode(';', $contentType, 2)[0]));
    }
}
