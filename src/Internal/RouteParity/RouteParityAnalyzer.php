<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\RouteParity;

use Closure;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiPathMatcher;
use Studio\Gesso\Spec\OpenApiServerBasePaths;
use Studio\Gesso\Validation\Support\MalformedSpecNode;

use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function ltrim;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function strval;
use function trim;

/**
 * Compares framework-neutral route descriptions with resolved OpenAPI
 * operations. Framework adapters only translate their routes into
 * RouteInput rows; every matching rule lives here.
 *
 * @internal Not part of the package's public API.
 *
 * @phpstan-type Filters array{prefix?: ?string, domains?: list<string>, excluded_route_names?: list<string>, excluded_operation_ids?: list<string>, excluded_openapi_paths?: list<string>}
 * @phpstan-type RouteInput array{methods: list<string>, uri: string, paths: list<string>, name: ?string, domain: ?string, fallback: bool, accepts?: Closure(): bool, id?: int}
 * @phpstan-type Operation array{spec: string, method: string, openapi_path: string, normalized_path: string, prefixed_paths: list<string>, operation_id: ?string}
 * @phpstan-type RegisteredRoute array{method: string, route_uri: string, normalized_path: string, route_name: ?string, domain: ?string, id: ?int}
 */
final class RouteParityAnalyzer
{
    /**
     * `uri` is the route as the framework declares it and feeds the filters
     * and the rows that are not matched per path; `paths` are the concrete
     * paths the route serves. Empty `methods` means the route takes any method.
     * `accepts` is an adapter-only filter; it runs right after the prefix
     * filter because it may be costly or throw (Laravel resolves controller
     * middleware).
     *
     * @param array<string, array<string, mixed>> $specs
     * @param iterable<RouteInput> $routes
     * @param list<string> $stripPrefixes
     * @param Filters $filters
     */
    public function analyze(array $specs, iterable $routes, array $stripPrefixes = [], array $filters = []): RouteParityResult
    {
        $operations = $this->collectOperations($specs);
        // Indexes are appended in operation order, so candidates keep the
        // order a linear scan would give.
        $byPath = [];
        $byPrefixedPath = [];
        foreach ($operations as $index => $operation) {
            $byPath[$operation['method']][$operation['normalized_path']][] = $index;
            foreach (array_unique($operation['prefixed_paths']) as $prefixedPath) {
                $byPrefixedPath[$operation['method']][$prefixedPath][] = $index;
            }
        }
        $serverBasePaths = $stripPrefixes === [];
        $registered = [];
        $ambiguous = [];
        $unsupported = [];
        $documentedMethods = array_unique(array_map(
            static fn(array $operation): string => $operation['method'],
            $operations,
        ));

        foreach ($routes as $route) {
            if (!$this->passesFilters($route, $filters)) {
                continue;
            }

            if ($route['fallback']) {
                $ambiguous[] = [
                    'kind' => 'fallback_route',
                    'method' => null,
                    'route_uri' => $this->displayUri($route['uri']),
                    'route_name' => $route['name'],
                    'domain' => $route['domain'],
                    'candidates' => [],
                ];

                continue;
            }

            if ($route['methods'] === []) {
                foreach ($route['paths'] as $uri) {
                    $normalizedPath = $this->normalizeRoutePath($uri, $stripPrefixes);
                    $anyMatched = false;
                    foreach ($documentedMethods as $method) {
                        if ($this->hasOperation($byPath, $byPrefixedPath, $method, $normalizedPath, $serverBasePaths)) {
                            $registered[] = $this->registeredEntry($method, $uri, $normalizedPath, $route);
                            $anyMatched = true;
                        }
                    }
                    if (!$anyMatched) {
                        $registered[] = $this->registeredEntry('ANY', $uri, $normalizedPath, $route);
                    }
                }

                continue;
            }

            $methods = array_values(array_unique(array_map(strtoupper(...), $route['methods'])));
            $hasGet = in_array('GET', $methods, true);

            foreach ($methods as $method) {
                if (!in_array(strtolower($method), OpenApiOperationResolver::FIXED_OPERATION_FIELDS, true) &&
                    !in_array($method, $documentedMethods, true)) {
                    $unsupported[] = [
                        'method' => $method,
                        'route_uri' => $this->displayUri($route['uri']),
                        'route_name' => $route['name'],
                        'domain' => $route['domain'],
                        'reason' => 'The method is not a fixed OpenAPI operation and is not declared by the selected specs.',
                    ];

                    continue;
                }

                foreach ($route['paths'] as $uri) {
                    $normalizedPath = $this->normalizeRoutePath($uri, $stripPrefixes);
                    if ($method === 'HEAD' && $hasGet && !$this->hasOperation($byPath, $byPrefixedPath, 'HEAD', $normalizedPath, $serverBasePaths)) {
                        continue;
                    }

                    $registered[] = $this->registeredEntry($method, $uri, $normalizedPath, $route);
                }
            }
        }

        $matched = [];
        $matchedRouteIds = [];
        $routeOnly = [];
        $matchedOperationIndexes = [];

        foreach ($registered as $route) {
            $candidateIndexes = $byPath[$route['method']][$route['normalized_path']] ?? [];
            // Server base paths apply only while no prefix is configured,
            // and only to a route that matches nothing as written (ADR 0008).
            if ($candidateIndexes === [] && $serverBasePaths) {
                $candidateIndexes = $byPrefixedPath[$route['method']][$route['normalized_path']] ?? [];
            }

            if ($candidateIndexes === []) {
                $routeOnly[] = $this->routeOnlyEntry($route);

                continue;
            }

            $candidateIndexesBySpec = [];
            foreach ($candidateIndexes as $index) {
                $candidateIndexesBySpec[$operations[$index]['spec']][] = $index;
            }

            foreach ($candidateIndexesBySpec as $indexesForSpec) {
                if (count($indexesForSpec) > 1) {
                    $candidates = [];
                    foreach ($indexesForSpec as $index) {
                        $operation = $operations[$index];
                        $matchedOperationIndexes[$index] = true;
                        $candidates[] = [
                            'spec' => $operation['spec'],
                            'method' => $operation['method'],
                            'openapi_path' => $operation['openapi_path'],
                        ];
                    }
                    $ambiguous[] = [
                        'kind' => 'multiple_openapi_operations',
                        'method' => $route['method'],
                        'route_uri' => $route['route_uri'],
                        'route_name' => $route['route_name'],
                        'domain' => $route['domain'],
                        'candidates' => $candidates,
                    ];

                    continue;
                }

                $index = $indexesForSpec[0];
                $operation = $operations[$index];
                $matchedOperationIndexes[$index] = true;
                $matchedRouteIds[] = $route['id'];
                $matched[] = [
                    'spec' => $operation['spec'],
                    'method' => $operation['method'],
                    'openapi_path' => $operation['openapi_path'],
                    'operation_id' => $operation['operation_id'],
                    'route_uri' => $route['route_uri'],
                    'route_name' => $route['route_name'],
                    'domain' => $route['domain'],
                ];
            }
        }

        $openApiOnly = [];
        $externalOperations = [];
        foreach ($operations as $index => $operation) {
            if (isset($matchedOperationIndexes[$index])) {
                continue;
            }

            $entry = [
                'spec' => $operation['spec'],
                'method' => $operation['method'],
                'openapi_path' => $operation['openapi_path'],
                'operation_id' => $operation['operation_id'],
            ];

            if ($this->isExcludedOperation($operation, $filters)) {
                $externalOperations[] = $entry;

                continue;
            }

            $openApiOnly[] = $entry;
        }

        return new RouteParityResult(
            specs: array_map(strval(...), array_keys($specs)),
            matched: $matched,
            documentedButNotRegistered: $openApiOnly,
            externalOperations: $externalOperations,
            registeredButUndocumented: $routeOnly,
            ambiguous: $ambiguous,
            unsupported: $unsupported,
            matchedRouteIds: $matchedRouteIds,
        );
    }

    /**
     * Documented-side exclusions only classify unmatched operations. A route
     * that implements an excluded operation is still reported as matched.
     *
     * @param Operation $operation
     * @param Filters $filters
     */
    private function isExcludedOperation(array $operation, array $filters): bool
    {
        $operationId = $operation['operation_id'];
        if ($operationId !== null) {
            foreach ($filters['excluded_operation_ids'] ?? [] as $pattern) {
                if ($this->matchesWildcard($pattern, $operationId)) {
                    return true;
                }
            }
        }

        foreach ($filters['excluded_openapi_paths'] ?? [] as $pattern) {
            if ($this->matchesWildcard($pattern, $operation['openapi_path'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array<string, mixed>> $specs
     *
     * @return list<Operation>
     */
    private function collectOperations(array $specs): array
    {
        $operations = [];

        foreach ($specs as $specName => $spec) {
            // PHP stores a numeric spec name such as "0" as an int key.
            $specName = (string) $specName;
            $paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];
            $prefixedPaths = [];
            foreach (OpenApiServerBasePaths::fromSpec($spec) as $basePath => $templates) {
                foreach ($templates as $template) {
                    $prefixedPaths[$template][] = $this->normalizeTemplate($basePath . $template);
                }
            }
            foreach ($paths as $path => $pathItem) {
                if (!is_string($path) || MalformedSpecNode::isMalformed($pathItem)) {
                    continue;
                }

                foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                    if (MalformedSpecNode::isMalformed($declared['operation'])) {
                        continue;
                    }

                    $method = OpenApiOperationResolver::normalizeMethodForKey($declared['method']);
                    $operations[] = [
                        'spec' => $specName,
                        'method' => $method,
                        'openapi_path' => $path,
                        'normalized_path' => $this->normalizeTemplate($path),
                        'prefixed_paths' => $prefixedPaths[$path] ?? [],
                        'operation_id' => is_string($declared['operation']['operationId'] ?? null)
                            ? $declared['operation']['operationId']
                            : null,
                    ];
                }
            }
        }

        return $operations;
    }

    /**
     * @param RouteInput $route
     * @param Filters $filters
     */
    private function passesFilters(array $route, array $filters): bool
    {
        $prefix = trim((string) ($filters['prefix'] ?? ''), '/');
        $uri = trim($route['uri'], '/');
        if ($prefix !== '' && $uri !== $prefix && !str_starts_with($uri, $prefix . '/')) {
            return false;
        }

        if (isset($route['accepts']) && !$route['accepts']()) {
            return false;
        }

        $domains = $filters['domains'] ?? [];
        if ($domains !== [] && !in_array($route['domain'] ?? '', $domains, true)) {
            return false;
        }

        $routeName = $route['name'];
        foreach ($filters['excluded_route_names'] ?? [] as $pattern) {
            if ($routeName !== null && $this->matchesWildcard($pattern, $routeName)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Same semantics as Laravel's Str::is() (12+): only `*` is a wildcard, so
     * `?` and `[` stay literal, unlike fnmatch().
     */
    private function matchesWildcard(string $pattern, string $value): bool
    {
        if ($pattern === '*' || $pattern === $value) {
            return true;
        }

        return preg_match('#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '\z#su', $value) === 1;
    }

    /** @param list<string> $stripPrefixes */
    private function normalizeRoutePath(string $uri, array $stripPrefixes): string
    {
        $requestPath = $this->displayUri($uri);
        $matcher = new OpenApiPathMatcher([], $stripPrefixes);
        $normalized = $matcher->normalizeRequestPath($requestPath)['path'];

        return $this->normalizeTemplate($normalized);
    }

    private function normalizeTemplate(string $path): string
    {
        $normalized = preg_replace('/\{[^{}]+\??\}/', '{}', $path);

        return $normalized === null ? $path : (rtrim($normalized, '/') ?: '/');
    }

    /**
     * @param array<string, array<string, list<int>>> $byPath
     * @param array<string, array<string, list<int>>> $byPrefixedPath
     */
    private function hasOperation(array $byPath, array $byPrefixedPath, string $method, string $normalizedPath, bool $serverBasePaths): bool
    {
        return isset($byPath[$method][$normalizedPath]) ||
            $serverBasePaths && isset($byPrefixedPath[$method][$normalizedPath]);
    }

    private function displayUri(string $uri): string
    {
        $trimmed = ltrim($uri, '/');

        return $trimmed === '' ? '/' : '/' . $trimmed;
    }

    /**
     * @param RouteInput $route
     *
     * @return RegisteredRoute
     */
    private function registeredEntry(string $method, string $uri, string $normalizedPath, array $route): array
    {
        return [
            'method' => $method,
            'route_uri' => $this->displayUri($uri),
            'normalized_path' => $normalizedPath,
            'route_name' => $route['name'],
            'domain' => $route['domain'],
            'id' => $route['id'] ?? null,
        ];
    }

    /**
     * @param RegisteredRoute $route
     *
     * @return array{method: string, route_uri: string, route_name: ?string, domain: ?string}
     */
    private function routeOnlyEntry(array $route): array
    {
        return [
            'method' => $route['method'],
            'route_uri' => $route['route_uri'],
            'route_name' => $route['route_name'],
            'domain' => $route['domain'],
        ];
    }
}
