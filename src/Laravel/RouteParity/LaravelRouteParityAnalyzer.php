<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\RouteParity;

use Generator;
use Illuminate\Routing\Route;
use Studio\Gesso\Internal\RouteParity\RouteParityAnalyzer;
use Studio\Gesso\Internal\RouteParity\RouteParityResult;

use function array_slice;
use function count;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function trim;

/**
 * Compares Laravel's registered routes with resolved OpenAPI operations.
 * Translates Laravel routes into RouteParityAnalyzer input; the matching
 * policy is framework-neutral and lives there.
 *
 * @internal Not part of the package's public API.
 *
 * @phpstan-import-type RouteInput from RouteParityAnalyzer
 *
 * @phpstan-type Filters array{prefix?: ?string, middleware?: list<string>, domains?: list<string>, excluded_route_names?: list<string>, excluded_operation_ids?: list<string>, excluded_openapi_paths?: list<string>}
 */
final class LaravelRouteParityAnalyzer
{
    /**
     * @param array<string, array<string, mixed>> $specs
     * @param iterable<Route> $routes
     * @param list<string> $stripPrefixes
     * @param Filters $filters
     */
    public function analyze(array $specs, iterable $routes, array $stripPrefixes = [], array $filters = []): RouteParityResult
    {
        $middleware = $filters['middleware'] ?? [];
        unset($filters['middleware']);

        return (new RouteParityAnalyzer())->analyze($specs, $this->inputs($routes, $middleware), $stripPrefixes, $filters);
    }

    /**
     * @param iterable<Route> $routes
     * @param list<string> $requiredMiddleware
     *
     * @return Generator<int, RouteInput>
     */
    private function inputs(iterable $routes, array $requiredMiddleware): Generator
    {
        $id = -1;
        foreach ($routes as $route) {
            $id++;
            // Laravel registers a route with no method under no verb, whereas the core reads an empty list as "any method".
            if ($route->methods() === [] && !$route->isFallback) {
                continue;
            }

            yield [
                'id' => $id,
                'methods' => $route->methods(),
                'uri' => $route->uri(),
                'paths' => $this->expandOptionalUri($route->uri()),
                'name' => $route->getName(),
                'domain' => $route->getDomain(),
                'fallback' => $route->isFallback,
                'accepts' => fn(): bool => $this->hasMiddleware($route, $requiredMiddleware),
            ];
        }
    }

    /** @param list<string> $requiredMiddleware */
    private function hasMiddleware(Route $route, array $requiredMiddleware): bool
    {
        $routeMiddleware = $route->gatherMiddleware();
        foreach ($requiredMiddleware as $middleware) {
            if (!in_array($middleware, $routeMiddleware, true)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function expandOptionalUri(string $uri): array
    {
        $segments = $uri === '/' ? [] : explode('/', trim($uri, '/'));
        $required = [];
        $optional = [];

        foreach ($segments as $segment) {
            if (preg_match('/^\{[^{}]+\?\}$/', $segment) === 1) {
                $optional[] = $segment;

                continue;
            }

            $required[] = $segment;
        }

        if ($optional === []) {
            return [$uri];
        }

        $expanded = [];
        for ($included = 0; $included <= count($optional); $included++) {
            $expanded[] = implode('/', [...$required, ...array_slice($optional, 0, $included)]);
        }

        return $expanded;
    }
}
