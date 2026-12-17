<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Symfony\RouteParity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\RouteParity\RouteParityAnalyzer;
use Studio\Gesso\Symfony\RouteParity\SymfonyRouteInputs;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function array_column;
use function array_map;
use function iterator_to_array;
use function str_replace;

final class SymfonyRouteInputsTest extends TestCase
{
    /** @return iterable<string, array{Route, list<string>, list<string>}> */
    public static function providePaths_are_the_ones_the_matcher_servesCases(): iterable
    {
        yield 'no default' => [new Route('/pets/{id}'), ['/pets/{id}'], ['/pets']];
        yield 'trailing default' => [new Route('/pets/{id}', ['id' => null]), ['/pets', '/pets/{id}'], []];
        yield 'two trailing defaults, each with its separator' => [
            new Route('/blog/{page}.{_format}', ['page' => 1, '_format' => 'html']),
            ['/blog', '/blog/{page}', '/blog/{page}.{_format}'],
            [],
        ];
        yield 'a default before a required variable stays required' => [
            new Route('/a/{x}/{y}', ['x' => 1]),
            ['/a/{x}/{y}'],
            ['/a/2'],
        ];
        yield 'every token optional keeps the leading slash' => [new Route('/{page}', ['page' => 1]), ['/', '/{page}'], []];
        yield 'an important variable is never optional' => [new Route('/pets/{!id}', ['id' => 1]), ['/pets/{!id}'], ['/pets']];
        yield 'a trailing slash ends the optional run' => [new Route('/pets/{id}/', ['id' => 1]), ['/pets/{id}/'], ['/pets/']];
    }

    /**
     * @param list<string> $expected
     * @param list<string> $notServed concrete paths the matcher must reject
     */
    #[Test]
    #[DataProvider('providePaths_are_the_ones_the_matcher_servesCases')]
    public function paths_are_the_ones_the_matcher_serves(Route $route, array $expected, array $notServed): void
    {
        $collection = new RouteCollection();
        $collection->add('r', $route);

        $this->assertSame($expected, iterator_to_array(SymfonyRouteInputs::from($collection), false)[0]['paths']);

        $matcher = new UrlMatcher($collection, new RequestContext());
        foreach ($expected as $path) {
            $concrete = str_replace(['{!id}', '{id}', '{page}', '{_format}', '{x}', '{y}'], ['7', '7', '2', 'json', '1', '2'], $path);
            $this->assertSame('r', $matcher->match($concrete)['_route'], $concrete);
        }
        foreach ($notServed as $path) {
            $this->assertSame([], $this->matchedRoute($matcher, $path), $path);
        }
    }

    /** PHP turns a numeric route name into an int array key. */
    #[Test]
    public function a_numeric_route_name_stays_a_string(): void
    {
        $collection = new RouteCollection();
        $collection->add('123', new Route('/pets'));

        $this->assertSame('123', iterator_to_array(SymfonyRouteInputs::from($collection), false)[0]['name']);
    }

    /** RouteCompiler rewrites a localized route's path the first time it compiles. */
    #[Test]
    public function a_localized_route_reports_its_compiled_uri_for_prefix_filters(): void
    {
        $collection = new RouteCollection();
        $collection->add('about.en', new Route(
            '/{_locale}/about',
            defaults: ['_locale' => 'en', '_canonical_route' => 'about'],
            requirements: ['_locale' => 'en'],
        ));

        $input = iterator_to_array(SymfonyRouteInputs::from($collection), false)[0];

        $this->assertSame('/en/about', $input['uri']);
        $this->assertSame(['/en/about'], $input['paths']);
    }

    #[Test]
    public function get_routes_gain_head_and_hosts_become_domains(): void
    {
        $collection = new RouteCollection();
        $collection->add('show', new Route('/pets', methods: ['GET'], host: 'api.example.test'));
        $collection->add('any', new Route('/any'));
        $collection->add('head', new Route('/head', methods: ['HEAD', 'GET']));

        $inputs = iterator_to_array(SymfonyRouteInputs::from($collection), false);

        $this->assertSame([['GET', 'HEAD'], [], ['HEAD', 'GET']], array_column($inputs, 'methods'));
        $this->assertSame(['api.example.test', null, null], array_column($inputs, 'domain'));
        $this->assertSame(['show', 'any', 'head'], array_column($inputs, 'name'));
        $this->assertSame([false, false, false], array_column($inputs, 'fallback'));
    }

    /**
     * The implicit HEAD drops out unless documented, and a route without
     * methods implements every documented method on its path or reports ANY.
     */
    #[Test]
    public function analyzer_rows_for_head_and_methodless_routes(): void
    {
        $spec = ['openapi' => '3.1.0', 'paths' => [
            '/pets' => ['get' => ['operationId' => 'list'], 'head' => ['operationId' => 'probe']],
            '/stores' => ['get' => ['operationId' => 'stores'], 'post' => ['operationId' => 'open']],
        ]];
        $collection = new RouteCollection();
        $collection->add('pets', new Route('/pets', methods: ['GET']));
        $collection->add('stores', new Route('/stores'));
        $collection->add('other', new Route('/other'));
        $collection->add('owners', new Route('/owners', methods: ['GET']));

        $result = (new RouteParityAnalyzer())->analyze(['s' => $spec], SymfonyRouteInputs::from($collection));

        $this->assertSame(['list', 'probe', 'stores', 'open'], array_column($result->matched, 'operation_id'));
        $this->assertSame(
            [['ANY', '/other'], ['GET', '/owners']],
            array_map(static fn(array $row): array => [$row['method'], $row['route_uri']], $result->registeredButUndocumented),
        );
    }

    /** @return array<string, mixed> */
    private function matchedRoute(UrlMatcher $matcher, string $path): array
    {
        try {
            return $matcher->match($path);
        } catch (ResourceNotFoundException) {
            return [];
        }
    }
}
