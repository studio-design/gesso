<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use RuntimeException;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Request\SecuritySchemeIntrospector;
use Studio\Gesso\Validation\Request\SecurityValidator;
use Studio\Gesso\Validation\Support\HeaderNormalizer;

use function array_key_first;
use function is_array;
use function is_string;
use function strtolower;

/**
 * Stands in for the credentials an operation requires and a test did not send,
 * as `actingAs()` and `loginUser()` tests do not. Only the validator's view of
 * the request gets them: the application has already answered.
 *
 * @internal The `auto_inject_dummy_credentials` settings of the Laravel and Symfony adapters.
 *
 * @phpstan-type Credential array{kind: 'apiKey', in: 'cookie'|'header'|'query', name: string}|array{kind: 'bearer'}
 */
final class DummyCredentials
{
    // Fixed values suffice: nothing evaluates them, they only satisfy the
    // spec's security check. The API key avoids `=` and `;`, so it is safe in
    // a cookie, a query and a header without escaping.
    private const BEARER_TOKEN = 'test-token';
    private const API_KEY = 'test-api-key';

    private function __construct() {}

    /**
     * The credentials to fill in; an empty list leaves the request as the test
     * sent it.
     *
     * `true` covers bearer and every apiKey scheme (header, cookie, query),
     * `'bearer'` bearer only.
     *
     * Errors walking the spec (unreadable file, no matching path, missing
     * operation) mean "nothing to fill in": the validator runs next and
     * reports the real error once.
     *
     * A slot the test populated keeps its value, even one that is malformed
     * and fails the security check. Empty strings and empty arrays count as
     * absent, as they do in
     * {@see SecurityValidator::checkApiKeySatisfied()}.
     *
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $queryParams
     *
     * @return list<Credential>
     */
    public static function missing(
        bool|string $mode,
        string $specName,
        string $method,
        string $path,
        array $headers,
        array $cookies,
        array $queryParams,
    ): array {
        if ($mode === false) {
            return [];
        }

        try {
            $spec = OpenApiSpecLoader::loadConfined($specName);
        } catch (RuntimeException) {
            // Broader Throwable keeps bubbling, so a programmer error is not
            // silently downgraded to "missing auth".
            return [];
        }

        $paths = $spec['paths'] ?? null;
        if (!is_array($paths)) {
            return [];
        }
        $matched = OpenApiSpecLoader::pathMatcher($specName)->matchOperation($path, $method, $paths)['path'] ?? null;
        $pathItem = $matched === null ? null : ($paths[$matched] ?? null);
        if (!is_array($pathItem)) {
            return [];
        }
        ['found' => $found, 'operation' => $operation] = OpenApiOperationResolver::resolve($pathItem, $method);
        if (!$found || !is_array($operation)) {
            return [];
        }

        $introspector = new SecuritySchemeIntrospector();
        if ($mode === true) {
            $candidates = $introspector->injectableCredentialsFor($spec, $operation);
        } else {
            $candidates = $introspector->endpointAcceptsBearer($spec, $operation) ? [['kind' => 'bearer']] : [];
        }
        if ($candidates === []) {
            return [];
        }

        $normalizedHeaders = HeaderNormalizer::normalize($headers);
        $missing = [];
        foreach ($candidates as $candidate) {
            $existing = match ($candidate['kind']) {
                'bearer' => $normalizedHeaders['authorization'] ?? null,
                'apiKey' => match ($candidate['in']) {
                    'header' => $normalizedHeaders[strtolower($candidate['name'])] ?? null,
                    'cookie' => $cookies[$candidate['name']] ?? null,
                    'query' => $queryParams[$candidate['name']] ?? null,
                },
            };
            if (!self::isPopulated($existing)) {
                $missing[] = $candidate;
            }
        }

        return $missing;
    }

    /**
     * @param list<Credential> $credentials
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $queryParams
     */
    public static function fill(array $credentials, array &$headers, array &$cookies, array &$queryParams): void
    {
        foreach ($credentials as $credential) {
            if ($credential['kind'] === 'bearer') {
                // Lower-cased as in Symfony's header bag, so that
                // HeaderNormalizer::normalize() keeps it.
                $headers['authorization'] = ['Bearer ' . self::BEARER_TOKEN];

                continue;
            }

            $name = $credential['name'];
            match ($credential['in']) {
                'header' => $headers[strtolower($name)] = [self::API_KEY],
                'cookie' => $cookies[$name] = self::API_KEY,
                'query' => $queryParams[$name] = self::API_KEY,
            };
        }
    }

    /**
     * Symfony's HeaderBag holds lists, its cookie and query bags plain values.
     */
    private static function isPopulated(mixed $value): bool
    {
        $first = is_array($value) ? ($value[array_key_first($value) ?? ''] ?? null) : $value;

        return is_string($first) && $first !== '';
    }
}
