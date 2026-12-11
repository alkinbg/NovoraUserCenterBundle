<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Avatar\AvatarAccountController;
use Novora\UserCenterBundle\Avatar\AvatarIdentityResolverInterface;
use Novora\UserCenterBundle\Avatar\AvatarImageProcessor;
use Novora\UserCenterBundle\Avatar\LocalAvatarStore;
use Novora\UserCenterBundle\Controller\AvatarImageController;
use Novora\UserCenterBundle\Directory\DirectoryAccess;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AvatarAccessTest extends TestCase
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
    public function testDeniedSelfServiceNeverReachesIdentityOrRateLimiter(bool $authenticated, bool $impersonating, bool $stateless, bool $firewallExists, bool $hasSession): void
    {
        $firewalls = $this->createStub(FirewallMap::class);
        $firewalls->method('getFirewallConfig')->willReturn($firewallExists ? new FirewallConfig('main', 'fixture_checker', stateless: $stateless) : null);
        $identities = $this->createMock(AvatarIdentityResolverInterface::class);
        $identities->expects(self::never())->method('resolve');
        $limiter = $this->createMock(RateLimiterFactoryInterface::class);
        $limiter->expects(self::never())->method('create');
        $controller = new AvatarAccountController(
            $this->configuration(),
            $this->authorization($authenticated, false, $impersonating),
            $this->tokens(),
            $identities,
            $this->store(),
            $this->createStub(CsrfTokenManagerInterface::class),
            $firewalls,
            $limiter,
            $this->createStub(UrlGeneratorInterface::class),
            new Environment(new ArrayLoader()),
        );
        $request = Request::create('/account/avatar', 'POST');
        if ($hasSession) {
            $request->setSession(new Session(new MockArraySessionStorage()));
        }
        $this->expectException(AccessDeniedException::class);

        $controller->manage($request);
    }

    public function testOrdinaryAccountCannotReadDirectoryImage(): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::never())->method('find');
        $authorization = $this->authorization(true, false, false);
        $actions = new AccountActions(new DirectoryAccess($this->configuration(), $authorization), $authorization, $this->tokens(), null, null);
        $controller = new AvatarImageController($actions, $directory, $this->store());
        $this->expectException(AccessDeniedException::class);

        $controller->image(Request::create('/admin/users/avatar/image?id=1'));
    }

    public function testDirectoryImageLookupUsesHostScope(): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::once())->method('find')->with('out-of-scope')->willReturn(null);
        $authorization = $this->authorization(true, true, false);
        $actions = new AccountActions(new DirectoryAccess($this->configuration(), $authorization), $authorization, $this->tokens(), null, null);
        $controller = new AvatarImageController($actions, $directory, $this->store());
        $this->expectException(NotFoundHttpException::class);

        $controller->image(Request::create('/admin/users/avatar/image?id=out-of-scope'));
    }

    public function testDisabledLocalStorageDoesNotQueryDirectory(): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::never())->method('find');
        $authorization = $this->authorization(true, true, false);
        $actions = new AccountActions(new DirectoryAccess($this->configuration(), $authorization), $authorization, $this->tokens(), null, null);
        $controller = new AvatarImageController($actions, $directory, null);
        $this->expectException(NotFoundHttpException::class);

        $controller->image(Request::create('/admin/users/avatar/image?id=1'));
    }

    private function configuration(): DirectoryConfiguration
    {
        return new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']]);
    }

    private function authorization(bool $authenticated, bool $administrator, bool $impersonating): AuthorizationCheckerInterface
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            'IS_AUTHENTICATED_FULLY' => $authenticated,
            'ROLE_USER_CENTER_ADMIN' => $administrator,
            'IS_IMPERSONATOR' => $impersonating,
            default => false,
        });

        return $authorization;
    }

    private function tokens(): TokenStorage
    {
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('viewer', null), 'main', ['ROLE_USER']));

        return $tokens;
    }

    private function store(): LocalAvatarStore
    {
        // Denied operations must never create this directory.
        return new LocalAvatarStore(sys_get_temp_dir().'/novora-denied-'.bin2hex(random_bytes(12)), 'fixture', new AvatarImageProcessor());
    }
}
