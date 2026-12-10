<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Import only when recovery is configured, under a public stateful firewall.
return static function (RoutingConfigurator $routes): void {
    $routes->import(__DIR__.'/../src/Recovery/RecoveryController.php', 'attribute');
};
