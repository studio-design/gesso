<?php

declare(strict_types=1);

namespace Studio\Gesso\Symfony;

use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Internal\Symfony\ExchangeListener;
use Studio\Gesso\Symfony\Command\GessoRoutesCommand;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function is_string;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Registers Gesso's Symfony console commands (`gesso:routes`) and, when
 * `symfony.auto_assert` or `symfony.auto_validate_request` is on in the
 * project's `gesso.php`, the listener {@see ValidatesOpenApiExchanges} uses to
 * validate every kernel exchange. Enable it for the environments that run
 * them, e.g. `['dev' => true, 'test' => true]` in `config/bundles.php`; it
 * needs FrameworkBundle's router.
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

        $projectDir = $container->getParameter('kernel.project_dir');
        $path = (is_string($projectDir) ? $projectDir : '.') . '/' . GessoConfig::FILENAME;
        // fileExists() tracks the file, so a debug kernel recompiles when it changes.
        $config = $container->fileExists($path) ? GessoConfig::loadAtBoot($path) : GessoConfig::defaults();
        $validateRequest = $config->bool('symfony.auto_validate_request');
        $assertResponse = $config->bool('symfony.auto_assert');
        if (!$validateRequest && !$assertResponse) {
            return;
        }

        // After ProfilerListener (-1024), so the profiler records the
        // exchange before a violation is thrown.
        $configurator->services()
            ->set('gesso.exchange_listener', ExchangeListener::class)
            ->args([$validateRequest, $assertResponse, $config->boolOrString('symfony.auto_inject_dummy_credentials')])
            ->tag('kernel.event_listener', ['event' => 'kernel.terminate', 'priority' => -2048])
            // Ahead of every framework kernel.request listener, which can throw.
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onRequest', 'priority' => 4096]);
    }
}
