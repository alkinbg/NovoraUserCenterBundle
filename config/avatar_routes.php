<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Import only when local avatar self-service is configured.
return static function (RoutingConfigurator $routes): void {
    $routes->import(__DIR__.'/../src/Avatar/AvatarAccountController.php', 'attribute');
};
