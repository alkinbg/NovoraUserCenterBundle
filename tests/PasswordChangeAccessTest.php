<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordChangeController;
use Novora\UserCenterBundle\Password\PasswordChangeHandlerInterface;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PasswordChangeAccessTest extends TestCase
{
    /** @return iterable<string, array{bool, bool, bool, bool, bool}> */
    public static function deniedContexts(): iterable
    {
        yield 'anonymous' => [false, false, false, true, true];
        yield 'impersonating' => [true, true, false, true, true];
        yield 'stateless firewall' => [true, false, true, true, true];
        yield 'missing firewall' => [true, false, false, false, true];
        yield 'missing session' => [true, false, false, true, false];
    }

    #[DataProvider('deniedContexts')]
    public function testDeniedContextsNeverReachFormsOrPasswordHandler(bool $authenticated, bool $impersonating, bool $stateless, bool $firewallExists, bool $hasSession): void
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            'IS_AUTHENTICATED_FULLY' => $authenticated,
            'IS_IMPERSONATOR' => $impersonating,
            default => false,
        });
        $firewalls = $this->createStub(FirewallMap::class);
        $firewalls->method('getFirewallConfig')->willReturn($firewallExists ? new FirewallConfig('main', 'fixture_checker', stateless: $stateless) : null);
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('viewer', null), 'main', ['ROLE_USER']));
        $forms = $this->createMock(FormFactoryInterface::class);
        $forms->expects(self::never())->method('createNamedBuilder');
        $handler = $this->createMock(PasswordChangeHandlerInterface::class);
        $handler->expects(self::never())->method('canChange');
        $handler->expects(self::never())->method('change');
        $limiter = $this->createMock(RateLimiterFactoryInterface::class);
        $limiter->expects(self::never())->method('create');
        $controller = new PasswordChangeController(
            new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']]),
            $authorization,
            $tokens,
            $forms,
            new PasswordPolicy(),
            $handler,
            $limiter,
            new PasswordActivityRecorder(null, null, null),
            new Environment(new ArrayLoader()),
            $this->createStub(UrlGeneratorInterface::class),
            'app_login',
            $this->createStub(CsrfTokenManagerInterface::class),
            $firewalls,
            $this->createStub(TranslatorInterface::class),
        );
        $request = Request::create('/account/password', 'POST');
        if ($hasSession) {
            $request->setSession(new Session(new MockArraySessionStorage()));
        }
        $this->expectException(AccessDeniedException::class);

        $controller->change($request);
    }
}
