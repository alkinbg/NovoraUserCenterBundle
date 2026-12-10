<?php

declare(strict_types=1);

use Novora\Demo\Kernel;
use Symfony\Component\HttpFoundation\Request;

if ('cli-server' !== PHP_SAPI || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('The Novora demonstration is for local development only.');
}

require dirname(__DIR__).'/vendor/autoload.php';

$kernel = new Kernel('dev', true);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
