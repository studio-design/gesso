<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Symfony\Fixture;

use Closure;
use Studio\Gesso\Symfony\GessoBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function dirname;

/**
 * A Symfony application whose one route answers with {@see self::$respond};
 * the project directory picks a gesso.php under
 * tests/fixtures/symfony-auto-validate/.
 */
final class ExchangeKernel extends Kernel
{
    use MicroKernelTrait;

    /** @var null|Closure(Request, Kernel): Response */
    public static ?Closure $respond = null;

    public function __construct(
        private readonly string $project,
        private readonly string $varDir,
        private readonly bool $withGessoBundle = true,
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if ($this->withGessoBundle) {
            yield new GessoBundle();
        }
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3) . '/fixtures/symfony-auto-validate/' . $this->project;
    }

    public function getCacheDir(): string
    {
        return $this->varDir . '/cache/' . $this->project . ($this->withGessoBundle ? '' : '-no-bundle');
    }

    public function getLogDir(): string
    {
        return $this->varDir . '/log';
    }

    public function respond(Request $request): Response
    {
        return (self::$respond ?? static fn(): Response => new Response('', 204))($request, $this);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'gesso-test', 'test' => true]);
        $container->services()->set(ResettableProbe::class)->public()->tag('kernel.reset', ['method' => 'reset']);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('any', '/{path}')->requirements(['path' => '.+'])->controller([$this, 'respond']);
    }
}
