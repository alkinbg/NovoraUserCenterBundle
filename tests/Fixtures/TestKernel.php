<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Novora\UserCenterBundle\NovoraUserCenterBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /** @param null|array<string, mixed> $novoraConfiguration */
    public function __construct(string $environment, bool $debug, private readonly ?array $novoraConfiguration = null)
    {
        parent::__construct($environment, $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new DoctrineBundle();
        yield new NovoraUserCenterBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/novora-user-center-test/'.getmypid().'/cache-'.hash('sha256', serialize($this->novoraConfiguration));
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/novora-user-center-test/'.getmypid().'/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'fixture-only-not-a-real-secret',
            'test' => true,
            'default_locale' => 'en',
            'translator' => ['fallbacks' => ['en']],
            'assets' => [],
        ]);
        $container->extension('twig', ['strict_variables' => true]);
        $container->extension('security', [
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
            'providers' => ['fixture_users' => ['memory' => ['users' => [
                'admin' => ['password' => 'fixture-password', 'roles' => ['ROLE_USER_CENTER_ADMIN']],
                'regular' => ['password' => 'fixture-password', 'roles' => ['ROLE_USER']],
            ]]]],
            'firewalls' => ['main' => ['stateless' => true, 'provider' => 'fixture_users', 'http_basic' => true]],
        ]);
        $container->extension('doctrine', [
            'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true],
            'orm' => [
                'auto_mapping' => false,
                'mappings' => ['Fixtures' => [
                    'is_bundle' => false,
                    'type' => 'attribute',
                    'dir' => __DIR__,
                    'prefix' => __NAMESPACE__,
                ]],
            ],
        ]);
        $container->extension('novora_user_center', $this->novoraConfiguration ?? [
            'user_class' => Account::class,
            'columns' => ['email' => ['label' => 'Email', 'searchable' => true]],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('fixture_host_users', '/admin/users')
            ->controller([HostUsersController::class, 'index'])
            ->methods(['GET', 'POST']);
        if (false !== ($this->novoraConfiguration['enabled'] ?? true)) {
            $routes->import($this->getProjectDir().'/config/routes.php')->prefix('/admin/user-center');
        }
    }
}
