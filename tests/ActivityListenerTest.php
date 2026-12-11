<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Novora\UserCenterBundle\Activity\ActivityIdentityResolverInterface;
use Novora\UserCenterBundle\Activity\ActivityListener;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

final class ActivityListenerTest extends TestCase
{
    private Connection $connection;
    private ActivityStore $store;
    private ActivityConfiguration $configuration;
    private TokenStorage $tokens;
    private ActivityIdentityResolverInterface $identities;
    private InteractiveAuthenticatorInterface $authenticator;
    private UsernamePasswordToken $actor;
    private UsernamePasswordToken $viewer;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new ActivitySchema($this->connection))->install();
        $this->configuration = new ActivityConfiguration('test-source', ['main']);
        $this->store = new ActivityStore($this->connection, $this->configuration);
        $this->tokens = new TokenStorage();
        $this->identities = $this->createStub(ActivityIdentityResolverInterface::class);
        $this->identities->method('resolve')->willReturnCallback(static fn (UserInterface $user): ?string => match ($user->getUserIdentifier()) {
            'admin' => '1',
            'viewer' => '2',
            default => null,
        });
        $this->identities->method('resolveFailedLogin')->willReturnOnConsecutiveCalls('2', null);
        $this->authenticator = $this->createStub(InteractiveAuthenticatorInterface::class);
        $this->authenticator->method('isInteractive')->willReturn(true);
        $this->actor = new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_USER']), 'main', ['ROLE_USER']);
        $this->viewer = new UsernamePasswordToken(new InMemoryUser('viewer', null, ['ROLE_USER']), 'main', ['ROLE_USER']);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testInteractiveLoginAndKnownFailureOnly(): void
    {
        $listener = $this->listener();
        $request = Request::create('/login', 'POST');
        $passport = new SelfValidatingPassport(new UserBadge('viewer', fn (): UserInterface => $this->viewer->getUser()));
        $this->tokens->setToken($this->viewer);
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->viewer, $request, null, 'main'));
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->viewer, $request, null, 'untracked'));
        $failure = new LoginFailureEvent(new BadCredentialsException(), $this->authenticator, $request, null, 'main', $passport);
        $listener->loginFailed($failure);
        $listener->loginFailed($failure);
        $types = array_column($this->store->history('2', time()), 'type');
        sort($types);

        self::assertSame(['login_failed', 'login_succeeded'], $types);
        self::assertArrayHasKey(ActivityIdentity::key('2'), $this->store->lastSeen(['2'], time()));
    }

    public function testRejectedOrReplacedLoginDoesNotRecordSuccessOrPresence(): void
    {
        $listener = $this->listener();
        $request = Request::create('/login', 'POST');
        $passport = new SelfValidatingPassport(new UserBadge('viewer', fn (): UserInterface => $this->viewer->getUser()));
        $this->tokens->setToken($this->viewer);
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->viewer, $request, new Response('', 403), 'main'));
        $this->tokens->setToken(null);
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->viewer, $request, null, 'main'));
        $this->tokens->setToken($this->actor);
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->viewer, $request, null, 'main'));

        self::assertSame([], $this->store->history('2', time()));
        self::assertSame([], $this->store->lastSeen(['2'], time()));
    }

    public function testLogoutDoesNotErasePresenceFromOtherSessions(): void
    {
        $this->store->touch('2', time());
        $listener = $this->listener();
        $listener->logout(new LogoutEvent(Request::create('/logout'), $this->viewer));
        $listener->logout(new LogoutEvent(Request::create('/logout'), null));

        self::assertSame(['logout'], array_column($this->store->history('2', time()), 'type'));
        self::assertArrayHasKey(ActivityIdentity::key('2'), $this->store->lastSeen(['2'], time()));
    }

    public function testSwitchHistoryDoesNotChangeTheTargetsPresence(): void
    {
        $request = Request::create('/switch', 'POST');
        $switch = new SwitchUserToken($this->viewer->getUser(), 'main', ['ROLE_USER'], $this->actor);
        $listener = $this->listener();
        $this->tokens->setToken($this->actor);
        $listener->switched(new SwitchUserEvent($request, $switch->getUser(), $switch));
        $this->tokens->setToken($switch);
        $listener->response($this->responseEvent($request));
        $listener->switched(new SwitchUserEvent($request, $this->actor->getUser(), $this->actor));
        $listener->logout(new LogoutEvent($request, $switch));
        $history = $this->store->history('2', time());
        $types = array_column($history, 'type');
        sort($types);

        self::assertSame(['impersonation_ended', 'impersonation_logout', 'impersonation_started'], $types);
        self::assertSame(['1', '1', '1'], array_column($history, 'actor_id'));
        self::assertSame([], $this->store->lastSeen(['2'], time()));
    }

    public function testResponseTrackingIsThrottledAndIgnoresErrorsAndSubrequests(): void
    {
        $request = Request::create('/account');
        $this->tokens->setToken($this->viewer);
        $listener = $this->listener();
        $listener->response($this->responseEvent($request, 403));
        $listener->response($this->responseEvent($request, 200, HttpKernelInterface::SUB_REQUEST));

        self::assertSame([], $this->store->lastSeen(['2'], time()));

        $listener->response($this->responseEvent($request));
        $first = $this->store->lastSeen(['2'], time());
        self::assertArrayHasKey(ActivityIdentity::key('2'), $first);
        $this->connection->executeStatement('DELETE FROM novora_uc_presence');
        $listener->response($this->responseEvent($request));

        self::assertSame([], $this->store->lastSeen(['2'], time()));
    }

    public function testStorageFailureDoesNotInterruptLogout(): void
    {
        $this->connection->executeStatement('DROP TABLE novora_uc_activity');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Novora activity recording failed.', self::callback(static fn (array $context): bool => ['exception_type'] === array_keys($context)));

        $this->listener($logger)->logout(new LogoutEvent(Request::create('/logout'), $this->viewer));
    }

    private function listener(?LoggerInterface $logger = null): ActivityListener
    {
        $trust = $this->createStub(AuthenticationTrustResolverInterface::class);
        $trust->method('isFullFledged')->willReturn(true);
        $firewalls = $this->createStub(FirewallMap::class);
        $firewalls->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'fixture_checker'));

        return new ActivityListener($this->store, $this->configuration, $this->identities, $this->tokens, $trust, $firewalls, $logger);
    }

    private function responseEvent(Request $request, int $status = 200, int $type = HttpKernelInterface::MAIN_REQUEST): ResponseEvent
    {
        if (!$request->hasSession()) {
            $session = new Session(new MockArraySessionStorage());
            $session->start();
            $request->setSession($session);
        }

        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, new Response('', $status));
    }
}
