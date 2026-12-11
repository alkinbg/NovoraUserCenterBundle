<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle;

use Novora\UserCenterBundle\DependencyInjection\BundleConfiguration;
use Novora\UserCenterBundle\DependencyInjection\ServiceRegistration;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class NovoraUserCenterBundle extends AbstractBundle
{
    protected string $extensionAlias = 'novora_user_center';

    public function configure(DefinitionConfigurator $definition): void
    {
        (new BundleConfiguration())->configure($definition);
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        if (!$config['enabled']) {
            return;
        }

        (new ServiceRegistration())->register($configurator->services(), $config);
    }
}
