<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Import only when enabled, with the same prefix as the directory routes.
return static function (RoutingConfigurator $routes): void {
    $routes->import(__DIR__.'/../src/SecurityCenter/SecurityCenterController.php', 'attribute');
};
