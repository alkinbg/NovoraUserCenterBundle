<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle;

use Novora\UserCenterBundle\Controller\DirectoryController;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DoctrineUserDirectory;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class NovoraUserCenterBundle extends AbstractBundle
{
    protected string $extensionAlias = 'novora_user_center';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('user_class')->defaultNull()->end()
                ->scalarNode('adapter')->defaultNull()->end()
                ->scalarNode('access_role')->defaultValue('ROLE_USER_CENTER_ADMIN')->cannotBeEmpty()->end()
                ->integerNode('page_size')->min(1)->max(100)->defaultValue(25)->end()
                ->scalarNode('status_column')->defaultNull()->end()
                ->arrayNode('columns')->useAttributeAsKey('name')->requiresAtLeastOneElement()->isRequired()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('field')->defaultNull()->end()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->enumNode('type')->values(['text', 'boolean', 'datetime', 'list'])->defaultValue('text')->end()
                            ->booleanNode('searchable')->defaultFalse()->end()
                            ->booleanNode('sortable')->defaultFalse()->end()
                            ->scalarNode('template')->defaultNull()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('design')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('layout')->defaultValue('@NovoraUserCenter/layout.html.twig')->end()
                        ->enumNode('theme')->values(['auto', 'light', 'dark'])->defaultValue('auto')->end()
                        ->scalarNode('title')->defaultValue('directory.title')->end()
                    ->end()
                ->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        if (null === $config['adapter'] && (null === $config['user_class'] || '' === $config['user_class'])) {
            throw new \InvalidArgumentException('Configure novora_user_center.user_class or a custom adapter.');
        }
        // Validate configuration before any request can reach the directory.
        new DirectoryConfiguration($config['access_role'], $config['columns'], $config['page_size'], $config['status_column'], $config['design']['layout'], $config['design']['theme'], $config['design']['title']);
        $services = $configurator->services();
        $services->set('novora_user_center.configuration', DirectoryConfiguration::class)
            ->args([$config['access_role'], $config['columns'], $config['page_size'], $config['status_column'], $config['design']['layout'], $config['design']['theme'], $config['design']['title']]);
        if (null === $config['adapter']) {
            $services->set('novora_user_center.directory.doctrine', DoctrineUserDirectory::class)
                ->args([service('doctrine'), $config['user_class'], service('novora_user_center.configuration')]);
            $services->alias(UserDirectoryInterface::class, 'novora_user_center.directory.doctrine');
        } else {
            $services->alias(UserDirectoryInterface::class, $config['adapter']);
        }
        $services->set(DirectoryController::class)
            ->args([service(UserDirectoryInterface::class), service('novora_user_center.configuration'), service('security.authorization_checker'), service('twig')])
            ->tag('controller.service_arguments');
    }
}
