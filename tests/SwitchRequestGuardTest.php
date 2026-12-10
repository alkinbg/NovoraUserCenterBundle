<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Account\AccountActionVoter;
use Novora\UserCenterBundle\Account\SwitchRequestGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SwitchRequestGuardTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function redirects(): iterable
    {
        yield 'entry' => ['viewer@example.test', 'app_dashboard', '/dashboard'];
        yield 'exit' => ['_exit', 'novora_user_center_index', '/admin/users'];
    }

    #[DataProvider('redirects')]
    public function testRedirectIsDerivedFromTrustedRoute(string $identifier, string $route, string $path): void
    {
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::once())->method('generate')->with($route)->willReturn($path);
        $guard = new SwitchRequestGuard($this->firewall($this->switchConfiguration()), $urls, 'app_dashboard');
        $request = Request::create('/admin/users/switch', 'POST', ['_novora_switch_user' => $identifier, '_csrf_token' => 'fixture']);

        $guard($this->event($request));

        self::assertSame($path, $request->attributes->get('_target_path'));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function invalidRequests(): iterable
    {
        yield 'GET' => ['/admin/users/switch', 'GET', ['_novora_switch_user' => 'viewer', '_csrf_token' => 'fixture']];
        yield 'query parameter' => ['/admin/users/switch?_target_path=/elsewhere', 'POST', ['_novora_switch_user' => 'viewer', '_csrf_token' => 'fixture']];
        yield 'redirect parameter' => ['/admin/users/switch', 'POST', ['_novora_switch_user' => 'viewer', '_csrf_token' => 'fixture', '_target_path' => 'https://example.test']];
        yield 'array identifier' => ['/admin/users/switch', 'POST', ['_novora_switch_user' => ['viewer'], '_csrf_token' => 'fixture']];
        yield 'missing token' => ['/admin/users/switch', 'POST', ['_novora_switch_user' => 'viewer']];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidRequests')]
    public function testMalformedRequestsAreRejectedBeforeTheFirewall(string $uri, string $method, array $body): void
    {
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::never())->method('generate');
        $guard = new SwitchRequestGuard($this->firewall($this->switchConfiguration()), $urls, 'app_dashboard');
        $this->expectException(BadRequestHttpException::class);

        $guard($this->event(Request::create($uri, $method, $body)));
    }

    public function testInsecureFirewallConfigurationIsRejected(): void
    {
        $configuration = $this->switchConfiguration();
        $configuration['enable_csrf'] = false;
        $guard = new SwitchRequestGuard($this->firewall($configuration), $this->createStub(UrlGeneratorInterface::class), 'app_dashboard');
        $this->expectException(NotFoundHttpException::class);

        $guard($this->event(Request::create('/admin/users/switch', 'POST', ['_novora_switch_user' => 'viewer', '_csrf_token' => 'fixture'])));
    }

    private function event(Request $request): RequestEvent
    {
        $request->attributes->set('_route', 'novora_user_center_switch');

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    /** @param array<string, mixed> $configuration */
    private function firewall(array $configuration): FirewallMap
    {
        $map = $this->createStub(FirewallMap::class);
        $map->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'fixture_checker', switchUser: $configuration));

        return $map;
    }

    /** @return array<string, mixed> */
    private function switchConfiguration(): array
    {
        return [
            'path' => 'novora_user_center_switch',
            'role' => AccountActionVoter::IMPERSONATE,
            'parameter' => '_novora_switch_user',
            'enable_csrf' => true,
            'csrf_parameter' => '_csrf_token',
            'csrf_token_id' => 'novora_user_center_switch',
            'csrf_token_manager' => 'security.csrf.token_manager',
        ];
    }
}
