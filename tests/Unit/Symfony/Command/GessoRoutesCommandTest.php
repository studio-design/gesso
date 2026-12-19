<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Symfony\Command;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Symfony\Command\GessoRoutesCommand;
use Studio\Gesso\Tests\Helpers\AssertsJsonDocumentSchema;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

use function array_column;
use function dirname;

final class GessoRoutesCommandTest extends TestCase
{
    use AssertsJsonDocumentSchema;

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiSpecLoader::reset();
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /**
     * JSON bypasses the console formatter, so route data that looks like a
     * style tag is neither stripped nor coloured, and a numeric route name is
     * still a string.
     */
    #[Test]
    public function json_is_written_raw_and_numeric_route_names_stay_strings(): void
    {
        $tester = $this->tester(['123' => '/api/v1/numeric', 'a<info>b</info>' => '/api/v1/<comment>tagged']);
        $tester->execute(['--format' => 'json'], ['decorated' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $document = self::assertMatchesPublishedSchema('symfony-routes', $tester->getDisplay());
        $this->assertSame(['123', 'a<info>b</info>'], array_column($document['registered_but_undocumented'], 'route_name'));
        $this->assertSame(['/api/v1/numeric', '/api/v1/<comment>tagged'], array_column($document['registered_but_undocumented'], 'route_uri'));
    }

    #[Test]
    public function a_numeric_route_name_can_be_excluded(): void
    {
        $tester = $this->tester(['123' => '/api/v1/numeric']);
        $tester->execute(['--exclude-route' => ['12*'], '--fail-on-undocumented' => true]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    /** @param array<int|string, string> $paths route name (a numeric one is an int key) => path */
    private function tester(array $paths): CommandTester
    {
        $router = new Router(new ClosureLoader(), static function () use ($paths): RouteCollection {
            $routes = new RouteCollection();
            foreach ($paths as $name => $path) {
                $routes->add((string) $name, new Route($path, methods: ['GET']));
            }

            return $routes;
        });

        return new CommandTester(new GessoRoutesCommand($router, dirname(__DIR__, 3) . '/fixtures/symfony-route-parity'));
    }
}
