<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Novora\UserCenterBundle\Activity\ActivityIdentityResolverInterface;
use Novora\UserCenterBundle\Risk\GeoLocationProviderInterface;
use Novora\UserCenterBundle\Risk\RiskConfiguration;
use Novora\UserCenterBundle\Risk\RiskKeys;
use Novora\UserCenterBundle\Risk\RiskListener;
use Novora\UserCenterBundle\Risk\RiskLocation;
use Novora\UserCenterBundle\Risk\RiskMonitor;
use Novora\UserCenterBundle\Risk\RiskSchema;
use Novora\UserCenterBundle\Risk\RiskStore;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class RiskListenerTest extends TestCase
{
    private Connection $connection;
    private RiskConfiguration $configuration;
    private RiskKeys $keys;
    private RiskStore $store;
    private TokenStorage $tokens;
    private UsernamePasswordToken $token;
    private InteractiveAuthenticatorInterface $authenticator;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new RiskSchema($this->connection))->install();
        $this->configuration = new RiskConfiguration('fixture', ['main']);
        $this->keys = new RiskKeys($this->configuration, str_repeat('fixture-', 8));
        $this->store = new RiskStore($this->connection, $this->configuration);
        $this->tokens = new TokenStorage();
        $this->token = new UsernamePasswordToken(new InMemoryUser('fixture@example.test', null), 'main', ['ROLE_USER']);
        $this->authenticator = $this->createStub(InteractiveAuthenticatorInterface::class);
        $this->authenticator->method('isInteractive')->willReturn(true);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testSuccessfulLoginTracksOnlyAcceptedInteractiveIdentityAndReducesLocation(): void
    {
        $geo = $this->createMock(GeoLocationProviderInterface::class);
        $geo->expects(self::once())->method('locate')->with('8.8.8.8')->willReturn(new RiskLocation('US', 40.7, -74.0, 50));
        $listener = $this->listener($geo);
        $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '8.8.8.8', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0']);
        $passport = new SelfValidatingPassport(new UserBadge('fixture@example.test', fn (): UserInterface => $this->token->getUser()));

        // A later security listener rejected or replaced the token.
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->token, $request, new Response('', 403), 'main'));
        $this->tokens->setToken($this->token);
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->token, $request, null, 'untracked'));
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->token, $request, new Response('', 302), 'main'));

        $rows = $this->connection->fetchAllAssociative('SELECT * FROM novora_uc_risk_events');
        self::assertCount(1, $rows);
        self::assertSame(ActivityIdentity::key('1'), $rows[0]['subject_key']);
        self::assertSame('US', $rows[0]['country']);
        self::assertNull($rows[0]['latitude']);
        self::assertNull($rows[0]['longitude']);
        self::assertNotNull($rows[0]['client_profile']);
        self::assertSame($this->keys->client('8.8.8.8'), $rows[0]['client_key']);
        self::assertStringNotContainsString('fixture@example.test', json_encode($rows, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('8.8.8.8', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function testFailedAndRecoveryRequestsDoNotPersistSubmittedIdentifierOrPerformGeolocation(): void
    {
        $geo = $this->createMock(GeoLocationProviderInterface::class);
        $geo->expects(self::never())->method('locate');
        $listener = $this->listener($geo);
        $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '8.8.8.8']);
        $passport = new SelfValidatingPassport(new UserBadge('unknown@example.test'));
        $listener->loginFailed(new LoginFailureEvent(new BadCredentialsException(), $this->authenticator, $request, null, 'main', $passport));
        $listener->recoveryRequested($request, 'unknown@example.test');
        $listener->loginFailed(new LoginFailureEvent(new BadCredentialsException(), $this->authenticator, $request, null, 'untracked', $passport));

        $rows = $this->connection->fetchAllAssociative('SELECT * FROM novora_uc_risk_events ORDER BY event_type');
        self::assertCount(2, $rows);
        self::assertSame(['login_failed', 'recovery_requested'], array_column($rows, 'event_type'));
        self::assertSame([null, null], array_column($rows, 'subject_key'));
        self::assertSame(array_fill(0, 2, $this->keys->target(null, 'unknown@example.test')), array_column($rows, 'target_key'));
        self::assertSame([null, null], array_column($rows, 'country'));
        self::assertStringNotContainsString('unknown@example.test', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function testPrivateAddressIsNotSentToProvider(): void
    {
        $geo = $this->createMock(GeoLocationProviderInterface::class);
        $geo->expects(self::never())->method('locate');
        $listener = $this->listener($geo);
        $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
        $this->tokens->setToken($this->token);
        $passport = new SelfValidatingPassport(new UserBadge('fixture@example.test', fn (): UserInterface => $this->token->getUser()));
        $listener->loginSucceeded(new LoginSuccessEvent($this->authenticator, $passport, $this->token, $request, null, 'main'));

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM novora_uc_risk_events WHERE country IS NULL'));
    }

    private function listener(?GeoLocationProviderInterface $geo): RiskListener
    {
        $identities = $this->createStub(ActivityIdentityResolverInterface::class);
        $identities->method('resolve')->willReturn('1');
        $identities->method('resolveFailedLogin')->willReturn(null);
        $firewalls = $this->createStub(FirewallMap::class);
        $firewalls->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'fixture_checker'));

        return new RiskListener($this->configuration, $this->keys, new RiskMonitor($this->store, [], null), $identities, $this->tokens, new AuthenticationTrustResolver(), $firewalls, $geo, false, null);
    }
}
