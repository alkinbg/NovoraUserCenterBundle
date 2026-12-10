<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Import only for the configured, security-enabled stateful firewall.
return static function (RoutingConfigurator $routes): void {
    $routes->import(__DIR__.'/../src/Session/SessionController.php', 'attribute');
};
