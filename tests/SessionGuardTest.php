<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Novora\UserCenterBundle\Session\SessionClient;
use Novora\UserCenterBundle\Session\SessionConfiguration;
use Novora\UserCenterBundle\Session\SessionGuard;
use Novora\UserCenterBundle\Session\SessionIdentityResolverInterface;
use Novora\UserCenterBundle\Session\SessionRecord;
use Novora\UserCenterBundle\Session\SessionSchema;
use Novora\UserCenterBundle\Session\SessionStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

final class SessionGuardTest extends TestCase
{
    private Connection $connection;
    private SessionStore $store;
    private SessionConfiguration $configuration;
    private TokenStorage $tokens;
    private SessionGuard $guard;
    private UsernamePasswordToken $actor;
    private UsernamePasswordToken $viewer;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->configuration = new SessionConfiguration('fixture', 'main', 120, 600, 30);
        (new SessionSchema($this->connection))->install();
        $this->store = new SessionStore($this->connection, $this->configuration);
        $this->tokens = new TokenStorage();
        $this->actor = new UsernamePasswordToken(new InMemoryUser('admin', null), 'main', ['ROLE_USER']);
        $this->viewer = new UsernamePasswordToken(new InMemoryUser('viewer', null), 'main', ['ROLE_USER']);
        $identities = $this->createStub(SessionIdentityResolverInterface::class);
        $identities->method('resolve')->willReturnCallback(static fn (UserInterface $user): string => $user->getUserIdentifier());
        $firewalls = $this->createStub(FirewallMap::class);
        $firewalls->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'fixture_checker'));
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/login');
        $this->guard = new SessionGuard($this->configuration, $this->store, $identities, $firewalls, $this->tokens, new AuthenticationTrustResolver(), $urls, 'app_login', null);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testInteractiveLoginRegistersAndSubsequentRequestChecksOwnership(): void
    {
        $session = $this->session();
        $login = $this->login($session, true);
        self::assertSame(302, $login->getResponse()?->getStatusCode());
        $reference = $session->get($this->configuration->sessionKey());
        self::assertIsString($reference);
        $record = $this->store->findActive($reference, time());
        self::assertNotNull($record);
        self::assertSame('Chrome', $record->client->browser);
        $request = $this->request($session);
        $event = $this->event($request);
        $this->guard->beforeFirewall($event);
        $this->guard->afterFirewall($event);
        self::assertFalse($event->hasResponse());
        self::assertEquals($record, $this->guard->checked($request));

        $this->tokens->setToken($this->viewer);
        $this->guard->afterFirewall($event);
        self::assertSame(303, $event->getResponse()?->getStatusCode());
        self::assertTrue($event->getResponse()?->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $event->getResponse()?->headers->get('X-Content-Type-Options'));
        self::assertNull($this->tokens->getToken());
        self::assertNull($session->get($this->configuration->sessionKey()));
        self::assertNull($this->store->findActive($reference, time()));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidMarkers(): iterable
    {
        yield 'revoked' => ['revoked'];
        yield 'expired' => ['expired'];
        yield 'missing' => ['missing'];
        yield 'malformed' => ['malformed'];
    }

    #[DataProvider('invalidMarkers')]
    public function testRevokedExpiredAndMissingRecordsStopBeforeFirewall(string $state): void
    {
        $session = $this->session();
        $now = time();
        $record = $this->store->register('admin', new SessionClient('Unknown', 'Unknown', 'Unknown'), 'expired' === $state ? $now - 600 : $now);
        $reference = $record->reference;
        if ('revoked' === $state) {
            $this->store->end($reference, $now);
        } elseif ('missing' === $state) {
            $this->store->forget('admin');
        } elseif ('malformed' === $state) {
            $reference = 'untrusted';
        }
        $session->set($this->configuration->sessionKey(), $reference);
        $this->tokens->setToken($this->actor);
        $event = $this->event($this->request($session, 'POST'));
        $this->guard->beforeFirewall($event);
        self::assertSame(303, $event->getResponse()?->getStatusCode());
        self::assertTrue($event->getResponse()?->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $event->getResponse()?->headers->get('X-Content-Type-Options'));
        self::assertSame('/login', $event->getResponse()?->headers->get('Location'));
        self::assertNull($this->tokens->getToken());
        self::assertNull($session->get($this->configuration->sessionKey()));
    }

    public function testExistingAuthenticationWithoutRegistrationIsNotSilentlyEnrolled(): void
    {
        $this->tokens->setToken($this->actor);
        $event = $this->event($this->request($this->session()));
        $this->guard->beforeFirewall($event);
        self::assertFalse($event->hasResponse());
        $this->guard->afterFirewall($event);
        self::assertSame(303, $event->getResponse()?->getStatusCode());
        self::assertTrue($event->getResponse()?->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $event->getResponse()?->headers->get('X-Content-Type-Options'));
        self::assertSame([], $this->store->forSubject('admin', time()));
    }

    public function testNonInteractiveAuthenticationIsNotEnrolled(): void
    {
        $session = $this->session();
        $event = $this->login($session, false);
        self::assertSame(403, $event->getResponse()?->getStatusCode());
        self::assertTrue($event->getResponse()?->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $event->getResponse()?->headers->get('X-Content-Type-Options'));
        self::assertNull($this->tokens->getToken());
        self::assertSame([], $this->store->forSubject('admin', time()));
    }

    public function testDatabaseFailureDeniesExecutionRatherThanAcceptingSession(): void
    {
        $session = $this->session();
        $this->login($session, true);
        $this->connection->executeStatement('DROP TABLE novora_uc_sessions');
        $event = $this->event($this->request($session));
        $this->guard->beforeFirewall($event);
        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertTrue($event->getResponse()?->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $event->getResponse()?->headers->get('X-Content-Type-Options'));
        self::assertStringNotContainsString('novora_uc_sessions', (string) $event->getResponse()?->getContent());
    }

    public function testImpersonationKeepsOriginalOwnerAndLogoutEndsRecord(): void
    {
        $session = $this->session();
        $this->login($session, true);
        $request = $this->request($session);
        $event = $this->event($request);
        $this->guard->beforeFirewall($event);
        $record = $this->guard->checked($request);
        self::assertInstanceOf(SessionRecord::class, $record);
        $switched = new SwitchUserToken($this->viewer->getUser(), 'main', ['ROLE_USER'], $this->actor);
        $this->guard->switched(new SwitchUserEvent($request, $switched->getUser(), $switched));
        $this->tokens->setToken($switched);
        $this->guard->afterFirewall($event);
        self::assertFalse($event->hasResponse());
        self::assertSame([], $this->store->forSubject('viewer', time()));
        $this->guard->switched(new SwitchUserEvent($request, $this->actor->getUser(), $this->actor));
        $this->guard->logout(new LogoutEvent($request, $this->actor));
        self::assertNull($this->store->findActive($record->reference, time()));
    }

    public function testSwitchWithoutManagedSessionIsDenied(): void
    {
        $request = $this->request($this->session());
        $this->tokens->setToken($this->actor);
        $this->expectException(AccessDeniedHttpException::class);

        $this->guard->switched(new SwitchUserEvent($request, $this->viewer->getUser(), new SwitchUserToken($this->viewer->getUser(), 'main', ['ROLE_USER'], $this->actor)));
    }

    public function testObservedDeauthenticationClosesRegistryRow(): void
    {
        $session = $this->session();
        $this->login($session, true);
        $request = $this->request($session);
        $this->guard->beforeFirewall($this->event($request));
        $record = $this->guard->checked($request);
        self::assertNotNull($record);
        $this->tokens->setToken(null);
        $session->invalidate();
        $this->guard->response(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        self::assertNull($this->store->findActive($record->reference, time()));
    }

    private function login(Session $session, bool $interactive): LoginSuccessEvent
    {
        $request = $this->request($session, 'POST');
        $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0');
        $this->tokens->setToken($this->actor);
        $authenticator = $this->createStub(InteractiveAuthenticatorInterface::class);
        $authenticator->method('isInteractive')->willReturn($interactive);
        $passport = new SelfValidatingPassport(new UserBadge('admin', fn (): UserInterface => $this->actor->getUser()));
        $event = new LoginSuccessEvent($authenticator, $passport, $this->actor, $request, new Response('', 302), 'main');
        $this->guard->loginSucceeded($event);

        return $event;
    }

    private function session(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        return $session;
    }

    private function request(Session $session, string $method = 'GET'): Request
    {
        $request = Request::create('/account', $method);
        $request->setSession($session);

        return $request;
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
