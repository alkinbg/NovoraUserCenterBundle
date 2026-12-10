<?php

declare(strict_types=1);

use Novora\UserCenterBundle\Session\SessionController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Import with the same prefix as the directory routes.
return static function (RoutingConfigurator $routes): void {
    $routes->add('novora_user_center_user_sessions', '/users/sessions')
        ->controller([SessionController::class, 'admin'])
        ->methods(['GET', 'POST']);
};
