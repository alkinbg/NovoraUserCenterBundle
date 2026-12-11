<?php

declare(strict_types=1);

use App\Kernel;
use Composer\InstalledVersions;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/vendor/autoload.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$state = $argv[1] ?? '';
verify(in_array($state, ['inactive', 'active', 'removed'], true), 'Unknown fixture state.');
verify(('removed' !== $state) === InstalledVersions::isInstalled('alkinbg/novora-user-center-bundle'), 'Unexpected installed package state.');
$kernel = new Kernel('test', true);

try {
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $routes = $container->get('router')->getRouteCollection();
    $active = 'active' === $state;
    $controller = 'Novora\UserCenterBundle\Controller\DirectoryController';
    verify($active === $container->has($controller), 'Unexpected directory controller state.');
    foreach ([
        'Novora\UserCenterBundle\Activity\ActivityListener',
        'Novora\UserCenterBundle\Risk\RiskListener',
        'Novora\UserCenterBundle\Session\SessionGuard',
        'Novora\UserCenterBundle\Recovery\RecoveryController',
        'Novora\UserCenterBundle\SecurityCenter\SecurityCenterController',
        'Novora\UserCenterBundle\Avatar\AvatarAccountController',
    ] as $service) {
        verify(!$container->has($service), 'Unexpected optional service: '.$service);
    }
    $names = array_filter(array_keys($routes->all()), static fn (string $name): bool => str_starts_with($name, 'novora_user_center_'));
    verify($active === ([] !== $names), 'Unexpected Novora routes.');
    verify(null !== $routes->get('host_users'), 'Original route missing.');
    if (!$active) {
        $request = Request::create('/admin/user-center/users', 'GET', [], [], [], ['PHP_AUTH_USER' => 'fixture-admin', 'PHP_AUTH_PW' => getenv('HOST_FIXTURE_PASSWORD')]);
        $response = $kernel->handle($request);
        verify(404 === $response->getStatusCode(), 'Inactive/removed installation exposes a route.');
        verify(!str_contains((string) $response->getContent(), 'ПРИМЕР Потребител'), 'Inactive/removed response exposes fixture data.');
        $kernel->terminate($request, $response);
    }
} finally {
    $kernel->shutdown();
}

echo 'NOVORA_FLEX state='.$state.' verified'.PHP_EOL;
