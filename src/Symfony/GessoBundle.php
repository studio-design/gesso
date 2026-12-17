<?php

declare(strict_types=1);

namespace Studio\Gesso\Symfony;

use Studio\Gesso\Symfony\Command\GessoRoutesCommand;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Registers Gesso's Symfony console commands (`gesso:routes`). Enable it for
 * the environments that run the commands, e.g. `['dev' => true, 'test' => true]`
 * in `config/bundles.php`; it needs FrameworkBundle's router.
 */
final class GessoBundle extends AbstractBundle
{
    /**
     * Symfony 6.4 names the last two parameters `$container, $builder`; the
     * types are the same in 6.4 through 8.x.
     *
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $configurator->services()
            ->set('gesso.command.routes', GessoRoutesCommand::class)
            ->args([service('router'), param('kernel.project_dir')])
            ->tag('console.command');
    }
}
