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
            if (null !== $config['user_class'] || null !== $config['adapter'] || [] !== $config['columns']
                || null !== $config['sessions']['identity_resolver'] || null !== $config['activity']['identity_resolver']
                || null !== $config['risk']['identity_resolver'] || null !== $config['recovery']['handler']
                || null !== $config['editing']['handler'] || null !== $config['impersonation']['adapter']
                || null !== $config['password']['change_handler'] || null !== $config['lifecycle']['handler']
                || [] !== $config['lifecycle']['operations'] || null !== $config['avatar']['name_column']
                || null !== $config['avatar']['storage_directory'] || $config['security_center']['enabled']) {
                throw new \InvalidArgumentException('Inactive Novora installation cannot contain a directory mapping or enabled modules. Follow the documented rollout and removal procedure.');
            }

            return;
        }

        (new ServiceRegistration())->register($configurator->services(), $config);
    }
}
