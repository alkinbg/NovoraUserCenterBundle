<?php

declare(strict_types=1);

namespace Novora\Demo;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Novora\Demo\Account\DemoAccountActions;
use Novora\Demo\Account\DemoActivityIdentityResolver;
use Novora\Demo\Account\DemoAvatarIdentityResolver;
use Novora\Demo\Account\DemoLifecycleHandler;
use Novora\Demo\Account\DemoPasswordChangeHandler;
use Novora\Demo\Account\DemoUserChecker;
use Novora\Demo\Command\SeedCommand;
use Novora\Demo\Recovery\DemoMailbox;
use Novora\Demo\Recovery\DemoRecoveryAccountHandler;
use Novora\Demo\Recovery\DemoResetPasswordRepository;
use Novora\Demo\Controller\LoginController;
use Novora\Demo\Entity\DemoAccount;
use Novora\UserCenterBundle\Account\AccountActionVoter;
use Novora\UserCenterBundle\NovoraUserCenterBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use SymfonyCasts\Bundle\ResetPassword\SymfonyCastsResetPasswordBundle;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new DoctrineBundle();
        yield new SymfonyCastsResetPasswordBundle();
        yield new NovoraUserCenterBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => '%env(APP_SECRET)%',
            'default_locale' => 'en',
            'translator' => ['fallbacks' => ['en']],
            'csrf_protection' => true,
            'form' => ['enabled' => true],
            'validation' => ['enabled' => true],
            'rate_limiter' => [
                'novora_password_change' => ['policy' => 'sliding_window', 'limit' => 6, 'interval' => '10 minutes'],
                'novora_avatar_change' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '10 minutes'],
                'novora_recovery_request' => ['policy' => 'sliding_window', 'limit' => 12, 'interval' => '10 minutes'],
                'novora_recovery_complete' => ['policy' => 'sliding_window', 'limit' => 40, 'interval' => '10 minutes'],
            ],
            'session' => [
                'handler_id' => null,
                'cookie_secure' => 'auto',
                'cookie_samesite' => 'lax',
                'cookie_httponly' => true,
            ],
            'assets' => [],
            'router' => ['default_uri' => 'https://demo.example.test'],
            'messenger' => [
                'transports' => [
                    'novora_recovery' => [
                        'dsn' => 'doctrine://default?queue_name=novora_recovery',
                        'options' => ['auto_setup' => false],
                        'retry_strategy' => ['max_retries' => 0],
                    ],
                ],
            ],
        ]);

        $container->extension('twig', ['strict_variables' => true]);

        $container->extension('doctrine', [
            'dbal' => [
                'default_connection' => 'default',
                'connections' => [
                    'default' => ['driver' => 'pdo_sqlite', 'path' => '%kernel.project_dir%/var/demo.sqlite'],
                    'activity' => ['driver' => 'pdo_sqlite', 'path' => '%kernel.project_dir%/var/activity.sqlite'],
                ],
            ],
            'orm' => [
                'auto_mapping' => false,
                'mappings' => [
                    'Demo' => [
                        'is_bundle' => false,
                        'type' => 'attribute',
                        'dir' => __DIR__.'/Entity',
                        'prefix' => 'Novora\Demo\Entity',
                    ],
                ],
            ],
        ]);

        $container->extension('symfonycasts_reset_password', [
            'request_password_repository' => DemoResetPasswordRepository::class,
            'lifetime' => 3600,
            'throttle_limit' => 300,
            'enable_garbage_collection' => false,
        ]);

        $supportsSwitch = self::VERSION_ID >= 80200;
        $container->extension('security', [
            'password_hashers' => [DemoAccount::class => 'auto'],
            'providers' => [
                'demo_accounts' => ['entity' => ['class' => DemoAccount::class, 'property' => 'email']],
            ],
            'firewalls' => [
                'main' => [
                    'lazy' => true,
                    'provider' => 'demo_accounts',
                    'user_checker' => DemoUserChecker::class,
                    'form_login' => [
                        'login_path' => 'demo_login',
                        'check_path' => 'demo_login',
                        'enable_csrf' => true,
                        'default_target_path' => 'novora_user_center_index',
                        'always_use_default_target_path' => true,
                    ],
                    ...($supportsSwitch ? ['switch_user' => [
                        'path' => 'novora_user_center_switch',
                        'role' => AccountActionVoter::IMPERSONATE,
                        'parameter' => '_novora_switch_user',
                        'enable_csrf' => true,
                        'csrf_parameter' => '_csrf_token',
                        'csrf_token_id' => 'novora_user_center_switch',
                    ]] : []),
                    'logout' => [
                        'path' => 'demo_logout',
                        'target' => 'demo_login',
                        'enable_csrf' => true,
                    ],
                ],
            ],
            'access_control' => [
                ['path' => '^/login
                ['path' => '^/admin(?:/|$)', 'roles' => 'IS_AUTHENTICATED_FULLY'],
                ['path' => '^/account(?:/|$)', 'roles' => 'IS_AUTHENTICATED_FULLY'],
            ],
        ]);

        $container->extension('novora_user_center', [
            'user_class' => DemoAccount::class,
            'page_size' => 12,
            'status_column' => 'status',
            'columns' => [
                'name' => [
                    'field' => 'displayName',
                    'label' => 'Name',
                    'searchable' => true,
                    'sortable' => true,
                    'template' => 'name-cell.html.twig',
                ],
                'email' => ['label' => 'Email', 'searchable' => true, 'sortable' => true],
                'department' => ['label' => 'Department', 'searchable' => true, 'sortable' => true],
                'roles' => ['field' => 'roles', 'label' => 'Roles', 'type' => 'list'],
                'status' => ['field' => 'enabled', 'label' => 'Account status', 'type' => 'boolean'],
                'registeredAt' => ['label' => 'Registered', 'type' => 'datetime', 'sortable' => true],
            ],
            'activity' => [
                'identity_resolver' => DemoActivityIdentityResolver::class,
                'source' => 'novora-demo',
                'connection' => 'doctrine.dbal.activity_connection',
                'firewalls' => ['main'],
            ],
            'password' => [
                'change_handler' => DemoPasswordChangeHandler::class,
                'rate_limiter' => 'limiter.novora_password_change',
                'login_route' => 'demo_login',
            ],
            'recovery' => [
                'handler' => DemoRecoveryAccountHandler::class,
                'public_origin' => 'https://demo.example.test',
                'sender' => 'security@example.test',
                'login_route' => 'demo_login',
                'request_transport' => 'messenger.transport.novora_recovery',
                'request_limiter' => 'limiter.novora_recovery_request',
                'completion_limiter' => 'limiter.novora_recovery_complete',
                'mailer' => DemoMailbox::class,
            ],
            'avatar' => [
                'name_column' => 'name',
                'storage_directory' => '%kernel.project_dir%/var/avatars',
                'source' => 'novora-demo',
                'identity_resolver' => DemoAvatarIdentityResolver::class,
                'rate_limiter' => 'limiter.novora_avatar_change',
            ],
            'lifecycle' => [
                'handler' => DemoLifecycleHandler::class,
                'operations' => ['create', 'roles', 'enable', 'disable', 'delete'],
            ],
            'editing' => ['handler' => DemoAccountActions::class],
            ...($supportsSwitch ? ['impersonation' => [
                'adapter' => DemoAccountActions::class,
                'landing_route' => 'demo_account',
            ]] : []),
            'design' => [
                'layout' => 'host_layout.html.twig',
                'theme' => 'auto',
            ],
        ]);

        $services = $container->services()
            ->defaults()
                ->autowire()
                ->autoconfigure()
        ;
        $services->set(LoginController::class)->tag('controller.service_arguments');
        $services->set(SeedCommand::class);
        $services->set(DemoAccountActions::class);
        $services->set(DemoActivityIdentityResolver::class);
        $services->set(DemoAvatarIdentityResolver::class);
        $services->set(DemoPasswordChangeHandler::class);
        $services->set(DemoLifecycleHandler::class);
        $services->set(DemoUserChecker::class);
        $services->set(DemoRecoveryAccountHandler::class);
        $services->set(DemoResetPasswordRepository::class);
        $services->set(DemoMailbox::class)->arg('$directory', '%kernel.project_dir%/var/mailbox');
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__.'/Controller/', 'attribute');
        $routes->import('@NovoraUserCenterBundle/config/routes.php')->prefix('/admin');
        $routes->import('@NovoraUserCenterBundle/config/password_routes.php');
        $routes->import('@NovoraUserCenterBundle/config/avatar_routes.php');
        $routes->import('@NovoraUserCenterBundle/config/recovery_routes.php');
    }
}
, 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/reset-password/', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/admin(?:/|$)', 'roles' => 'IS_AUTHENTICATED_FULLY'],
                ['path' => '^/account(?:/|$)', 'roles' => 'IS_AUTHENTICATED_FULLY'],
            ],
        ]);

        $container->extension('novora_user_center', [
            'user_class' => DemoAccount::class,
            'page_size' => 12,
            'status_column' => 'status',
            'columns' => [
                'name' => [
                    'field' => 'displayName',
                    'label' => 'Name',
                    'searchable' => true,
                    'sortable' => true,
                    'template' => 'name-cell.html.twig',
                ],
                'email' => ['label' => 'Email', 'searchable' => true, 'sortable' => true],
                'department' => ['label' => 'Department', 'searchable' => true, 'sortable' => true],
                'roles' => ['field' => 'roles', 'label' => 'Roles', 'type' => 'list'],
                'status' => ['field' => 'enabled', 'label' => 'Account status', 'type' => 'boolean'],
                'registeredAt' => ['label' => 'Registered', 'type' => 'datetime', 'sortable' => true],
            ],
            'activity' => [
                'identity_resolver' => DemoActivityIdentityResolver::class,
                'source' => 'novora-demo',
                'connection' => 'doctrine.dbal.activity_connection',
                'firewalls' => ['main'],
            ],
            'password' => [
                'change_handler' => DemoPasswordChangeHandler::class,
                'rate_limiter' => 'limiter.novora_password_change',
                'login_route' => 'demo_login',
            ],
            'avatar' => [
                'name_column' => 'name',
                'storage_directory' => '%kernel.project_dir%/var/avatars',
                'source' => 'novora-demo',
                'identity_resolver' => DemoAvatarIdentityResolver::class,
                'rate_limiter' => 'limiter.novora_avatar_change',
            ],
            'lifecycle' => [
                'handler' => DemoLifecycleHandler::class,
                'operations' => ['create', 'roles', 'enable', 'disable', 'delete'],
            ],
            'editing' => ['handler' => DemoAccountActions::class],
            ...($supportsSwitch ? ['impersonation' => [
                'adapter' => DemoAccountActions::class,
                'landing_route' => 'demo_account',
            ]] : []),
            'design' => [
                'layout' => 'host_layout.html.twig',
                'theme' => 'auto',
            ],
        ]);

        $services = $container->services()
            ->defaults()
                ->autowire()
                ->autoconfigure()
        ;
        $services->set(LoginController::class)->tag('controller.service_arguments');
        $services->set(SeedCommand::class);
        $services->set(DemoAccountActions::class);
        $services->set(DemoActivityIdentityResolver::class);
        $services->set(DemoAvatarIdentityResolver::class);
        $services->set(DemoPasswordChangeHandler::class);
        $services->set(DemoLifecycleHandler::class);
        $services->set(DemoUserChecker::class);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__.'/Controller/', 'attribute');
        $routes->import('@NovoraUserCenterBundle/config/routes.php')->prefix('/admin');
        $routes->import('@NovoraUserCenterBundle/config/password_routes.php');
        $routes->import('@NovoraUserCenterBundle/config/avatar_routes.php');
    }
}
