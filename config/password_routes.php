<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Import only when password.change_handler is configured, under the host's
// authenticated stateful firewall (not necessarily an administrator prefix).
return static function (RoutingConfigurator $routes): void {
    $routes->import(__DIR__.'/../src/Password/PasswordChangeController.php', 'attribute');
};
