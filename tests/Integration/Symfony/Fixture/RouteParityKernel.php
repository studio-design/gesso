<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony\Fixture;

use Studio\Gesso\Symfony\GessoBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function dirname;

/**
 * A Symfony application against tests/fixtures/specs/route-parity.json: one
 * undocumented route, one unimplemented operation (`deleteMissing`), and a
 * route the fixture's gesso.php excludes.
 */
final class RouteParityKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $varDir)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new GessoBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3) . '/fixtures/symfony-route-parity';
    }

    public function getCacheDir(): string
    {
        return $this->varDir . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->varDir . '/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'gesso-test', 'test' => true]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('pets_list', '/api/v1/pets')->methods(['GET']);
        $routes->add('pets_create', '/api/v1/pets')->methods(['POST']);
        $routes->add('pets_show', '/api/v1/pets/{id}')->methods(['GET']);
        $routes->add('optional', '/api/v1/optional/{optionalId}')->methods(['GET'])->defaults(['optionalId' => null]);
        $routes->add('undocumented', '/api/v1/undocumented')->methods(['GET']);
        $routes->add('internal.health', '/api/internal/health')->methods(['GET']);
    }
}
