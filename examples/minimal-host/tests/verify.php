<?php

declare(strict_types=1);

use App\Kernel;
use Composer\InstalledVersions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function request(string $path, ?string $identity, string $method = 'GET'): Response
{
    $kernel = new Kernel('test', true);
    try {
        $server = null === $identity ? [] : ['PHP_AUTH_USER' => $identity, 'PHP_AUTH_PW' => getenv('HOST_FIXTURE_PASSWORD')];
        $request = Request::create($path, $method, [], [], [], $server);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    } finally {
        $kernel->shutdown();
    }
}

foreach (['GET', 'POST'] as $method) {
    $response = request('/admin/users', 'fixture-admin', $method);
    check(200 === $response->getStatusCode() && 'Existing host administration' === $response->getContent(), 'Original host route was not preserved.');
}
check(401 === request('/admin/users', null)->getStatusCode(), 'Existing host firewall changed.');
if ('before' === ($argv[1] ?? '')) {
    check(!InstalledVersions::isInstalled('alkinbg/novora-user-center-bundle'), 'The baseline must not contain Novora.');
    echo "NOVORA_HOST baseline=pass\n";

    return;
}

check(InstalledVersions::isInstalled('alkinbg/novora-user-center-bundle'), 'The package must be installed as a host dependency.');
foreach (['phpunit/phpunit', 'symfonycasts/reset-password-bundle', 'symfony/mailer', 'symfony/messenger'] as $package) {
    check(!InstalledVersions::isInstalled($package), 'Unexpected optional/dev package in the minimal host: '.$package);
}
$path = '/admin/user-center/users';
foreach ([$path, $path.'/detail?id=E-003'] as $url) {
    foreach ([[null, 401], ['fixture-reader', 403], ['fixture-admin', 200]] as [$identity, $status]) {
        $response = request($url, $identity);
        check($status === $response->getStatusCode(), 'Unexpected directory status: '.$response->getStatusCode());
        check($response->headers->hasCacheControlDirective('private') && $response->headers->hasCacheControlDirective('no-store'), 'Directory response must remain private.');
        if (200 !== $status) {
            check(!str_contains((string) $response->getContent(), 'ПРИМЕР Потребител'), 'Unauthorized response contained account data.');
        }
    }
}
$response = request($path.'?'.http_build_query(['q' => 'пример', 'status' => 'disabled']), 'fixture-admin');
$html = (string) $response->getContent();
check(200 === $response->getStatusCode() && str_contains($html, '00003') && str_contains($html, 'ПРИМЕР Потребител'), 'Documented Employee columns and Unicode search must work.');
check(!str_contains($html, 'Fixture Administrator'), 'Search/status filtering returned an unexpected account.');
check(str_contains($html, 'id=E-003'), 'Directory must use the existing stable primary key, not the login identifier.');
check(404 === request($path.'/detail?id=e-003', 'fixture-admin')->getStatusCode(), 'Canonical string ID comparison changed.');
check(404 === request($path.'/edit?id=E-003', 'fixture-admin')->getStatusCode(), 'Editing must remain disabled.');
check(404 === request($path.'/lifecycle/delete?id=E-003', 'fixture-admin')->getStatusCode(), 'Lifecycle must remain disabled.');
check(404 === request('/reset-password/request', 'fixture-admin')->getStatusCode(), 'Recovery route must not be imported.');
check(404 === request('/account/sessions', 'fixture-admin')->getStatusCode(), 'Session route must not be imported.');
check(is_file(dirname(__DIR__).'/public/bundles/novorausercenter/user-center.css'), 'The documented assets installation must publish CSS.');
echo "NOVORA_HOST manual_install=pass route_isolation=pass firewall=pass projection=pass optional_dependencies=absent\n";
