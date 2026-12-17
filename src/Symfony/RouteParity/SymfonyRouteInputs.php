<?php

declare(strict_types=1);

namespace Studio\Gesso\Symfony\RouteParity;

use Generator;
use Studio\Gesso\Internal\RouteParity\RouteParityAnalyzer;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function array_reverse;
use function count;
use function in_array;

/**
 * Translates Symfony's route collection into RouteParityAnalyzer input; the
 * matching policy is framework-neutral and lives there.
 *
 * @internal Not part of the package's public API.
 *
 * @phpstan-import-type RouteInput from RouteParityAnalyzer
 */
final class SymfonyRouteInputs
{
    /**
     * Requirements, conditions and schemes are ignored: parity compares paths
     * and methods. A localized route is already one route per locale
     * (`name.en`, `name.fr`) in the collection.
     *
     * @return Generator<int, RouteInput>
     */
    public static function from(RouteCollection $routes): Generator
    {
        foreach ($routes->all() as $name => $route) {
            $methods = $route->getMethods();
            // UrlMatcher serves HEAD with a GET route; the analyzer drops that
            // HEAD unless the spec documents one, as for Laravel.
            if (in_array('GET', $methods, true) && !in_array('HEAD', $methods, true)) {
                $methods[] = 'HEAD';
            }
            $host = $route->getHost();
            // Compiling a localized route (`_canonical_route` with a fixed
            // `_locale`) rewrites its path, so read the URI after it.
            $paths = self::paths($route);

            yield [
                'methods' => $methods,
                'uri' => $route->getPath(),
                'paths' => $paths,
                'name' => (string) $name,
                'domain' => $host === '' ? null : $host,
                'fallback' => false,
            ];
        }
    }

    /**
     * Every path the route matches. RouteCompiler makes each trailing
     * variable with a default (and no `!`) optional together with its
     * separator, so `/blog/{page}.{_format}` also serves `/blog/{page}` and
     * `/blog`; when every token is optional the leading separator stays.
     *
     * @return list<string>
     */
    private static function paths(Route $route): array
    {
        // CompiledRoute keeps its tokens last-first.
        $tokens = array_reverse($route->compile()->getTokens());
        $count = count($tokens);
        $firstOptional = $count;
        for ($i = $count - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if ($token[0] !== 'variable' || ($token[5] ?? false) || !$route->hasDefault($token[3])) {
                break;
            }
            $firstOptional = $i;
        }

        if ($firstOptional === $count) {
            return [$route->getPath()];
        }

        $paths = [];
        for ($kept = $firstOptional; $kept <= $count; $kept++) {
            $path = '';
            for ($i = 0; $i < $kept; $i++) {
                $token = $tokens[$i];
                $path .= $token[0] === 'text'
                    ? $token[1]
                    : $token[1] . '{' . (($token[5] ?? false) ? '!' : '') . $token[3] . '}';
            }
            $paths[] = $path === '' ? '/' : $path;
        }

        return $paths;
    }
}
