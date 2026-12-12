<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Novora\UserCenterBundle\Recovery\RecoveryAccountHandlerInterface;
use Novora\UserCenterBundle\Recovery\RecoveryController;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxWriterInterface;
use Novora\UserCenterBundle\Recovery\RecoveryPersistence;
use Novora\UserCenterBundle\Recovery\RecoveryRequest;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use Novora\UserCenterBundle\Recovery\RecoverySettings;
use Novora\UserCenterBundle\Recovery\RecoveryTokenStoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Constraints\NotCompromisedPasswordValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class RecoveryControllerTest extends TestCase
{
    private const string TOKEN = 'abcdefghijklmnopqrstABCDEFGHIJKLMNOPQRST';
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    /** @return iterable<string, array{bool, bool, bool, bool}> */
    public static function deniedVisitors(): iterable
    {
        yield 'authenticated' => [true, false, true, true];
        yield 'stateless' => [false, true, true, true];
        yield 'missing firewall' => [false, false, false, true];
        yield 'missing session' => [false, false, true, false];
    }

    #[DataProvider('deniedVisitors')]
    public function testDeniedVisitorsCannotEnqueue(bool $authenticated, bool $stateless, bool $hasFirewall, bool $hasSession): void
    {
        $tokens = new TokenStorage();
        if ($authenticated) {
            $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('viewer', null), 'main', ['ROLE_USER']));
        }
        $queue = $this->createMock(SenderInterface::class);
        $queue->expects(self::never())->method('send');
        $controller = $this->controller(queue: $queue, securityTokens: $tokens, firewall: $hasFirewall ? new FirewallConfig('main', 'fixture_checker', stateless: $stateless) : null, missingFirewall: !$hasFirewall);
        $request = Request::create('/reset-password/request', 'POST');
        if ($hasSession) {
            $request->setSession(new Session(new MockArraySessionStorage()));
        }
        $this->expectException(AccessDeniedException::class);

        $controller->request($request);
    }

    public function testRequestEnqueuesWithoutLookingUpAccountAndRedirectsGenerically(): void
    {
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->expects(self::never())->method('findRecipient');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::never())->method('generateResetToken');
        $queue = $this->createMock(SenderInterface::class);
        $queue->expects(self::exactly(2))->method('send')->willReturnCallback(static function (Envelope $envelope): Envelope {
            $message = $envelope->getMessage();
            self::assertInstanceOf(RecoveryRequest::class, $message);
            self::assertContains($message->identifier, ['known@example.test', 'unknown@example.test']);

            return $envelope;
        });
        $controller = $this->controller($accounts, $tokens, $queue);
        $session = new Session(new MockArraySessionStorage());

        foreach (['known@example.test', 'unknown@example.test'] as $identifier) {
            $response = $controller->request($this->request('/reset-password/request', 'POST', $session, [
                'recovery_request' => ['_token' => 'fixture', 'identifier' => $identifier],
            ]));
            self::assertSame(303, $response->getStatusCode());
            self::assertSame('/reset-password/check-email', $response->headers->get('Location'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
        self::assertSame('generic check', $controller->check($this->request('/reset-password/check-email', 'GET', $session))->getContent());
    }

    public function testInvalidCsrfAndRateLimitRejectBeforeQueue(): void
    {
        $queue = $this->createMock(SenderInterface::class);
        $queue->expects(self::never())->method('send');
        $session = new Session(new MockArraySessionStorage());
        $request = $this->request('/reset-password/request', 'POST', $session, [
            'recovery_request' => ['_token' => 'invalid', 'identifier' => 'viewer@example.test'],
        ]);

        try {
            $this->controller(queue: $queue)->request($request);
            self::fail('Invalid CSRF accepted.');
        } catch (AccessDeniedHttpException) {
            self::assertTrue(true);
        }

        $this->expectException(TooManyRequestsHttpException::class);

        $this->controller(queue: $queue, allowRequests: false)->request($request);
    }

    public function testVerifyRedirectsWithoutConsumingAndMalformedLinkClearsSession(): void
    {
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::never())->method('validateTokenAndFetchUser');
        $tokens->expects(self::never())->method('removeResetRequest');
        $controller = $this->controller(resetTokens: $tokens);
        $session = new Session(new MockArraySessionStorage());
        $response = $controller->verify($this->request('/reset-password/verify?token='.self::TOKEN, 'GET', $session));
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/reset-password/complete', $response->headers->get('Location'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));

        $controller->verify($this->request('/reset-password/verify?token=malformed', 'GET', $session));
        self::assertSame(400, $controller->complete($this->request('/reset-password/complete', 'GET', $session))->getStatusCode());
    }

    public function testVerifyCannotKeepBearerTokenIfSessionMigrationFails(): void
    {
        $session = $this->createMock(SessionInterface::class);
        $session->expects(self::once())->method('remove')->with('_novora_recovery_token');
        $session->expects(self::once())->method('migrate')->with(true)->willReturn(false);
        $session->expects(self::never())->method('set');
        $request = Request::create('/reset-password/verify?token='.self::TOKEN);
        $request->setSession($session);
        $this->expectException(ServiceUnavailableHttpException::class);

        $this->controller()->verify($request);
    }

    public function testCompleteUsesPolicyThenInvalidatesAnonymousSession(): void
    {
        $user = new InMemoryUser('viewer', null);
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('canRecover')->willReturn(true);
        $accounts->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->connection->transactional($operation));
        $password = 'Synthetic-Fixture-Password-5831';
        $accounts->expects(self::once())->method('savePassword')->with($user, $password);
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::exactly(4))->method('validateTokenAndFetchUser')->with(self::TOKEN)->willReturn($user);
        $tokens->expects(self::once())->method('removeResetRequest')->with(self::TOKEN);
        $controller = $this->controller($accounts, $tokens);
        $session = new Session(new MockArraySessionStorage());
        $controller->verify($this->request('/reset-password/verify?token='.self::TOKEN, 'GET', $session));
        self::assertSame(200, $controller->complete($this->request('/reset-password/complete', 'GET', $session))->getStatusCode());

        foreach (['short', $password] as $value) {
            $response = $controller->complete($this->request('/reset-password/complete', 'POST', $session, [
                'recovery_complete' => ['_token' => 'fixture', 'new' => ['first' => $value, 'second' => $value]],
            ]));
            self::assertSame('short' === $value ? 422 : 303, $response->getStatusCode());
        }
        self::assertSame('/login', $response->headers->get('Location'));
        self::assertSame(400, $controller->complete($this->request('/reset-password/complete', 'GET', $session))->getStatusCode());
    }

    public function testBreachCheckRunsOncePerSubmissionOutsideTheWriteLockAndAllowsRetry(): void
    {
        $password = 'Synthetic-Fixture-Password-5831';
        $calls = 0;
        $client = new MockHttpClient(function () use (&$calls, $password): MockResponse {
            self::assertFalse($this->connection->isTransactionActive());
            ++$calls;

            return new MockResponse(1 === $calls ? substr(strtoupper(sha1($password)), 5).':4' : '');
        });
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('canRecover')->willReturn(true);
        $accounts->expects(self::once())->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->connection->transactional($operation));
        $accounts->expects(self::once())->method('savePassword');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->method('validateTokenAndFetchUser')->willReturn(new InMemoryUser('viewer', null));
        $tokens->expects(self::once())->method('removeResetRequest');
        $controller = $this->controller($accounts, $tokens, client: $client);
        $session = new Session(new MockArraySessionStorage());
        $controller->verify($this->request('/reset-password/verify?token='.self::TOKEN, 'GET', $session));

        foreach ([$password, 'Another-Synthetic-Password-7815'] as $index => $value) {
            $response = $controller->complete($this->request('/reset-password/complete', 'POST', $session, [
                'recovery_complete' => ['_token' => 'fixture', 'new' => ['first' => $value, 'second' => $value]],
            ]));
            self::assertSame(0 === $index ? 422 : 303, $response->getStatusCode());
            self::assertSame($index + 1, $calls);
        }
    }

    private function controller(
        ?RecoveryAccountHandlerInterface $accounts = null,
        ?RecoveryTokenStoreInterface $resetTokens = null,
        ?SenderInterface $queue = null,
        ?TokenStorage $securityTokens = null,
        ?FirewallConfig $firewall = null,
        bool $missingFirewall = false,
        bool $allowRequests = true,
        ?MockHttpClient $client = null,
    ): RecoveryController {
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturnCallback(static fn (CsrfToken $token): bool => 'fixture' === $token->getValue());
        $csrf->method('getToken')->willReturnCallback(static fn (string $id): CsrfToken => new CsrfToken($id, 'fixture'));
        $validator = Validation::createValidatorBuilder()->setConstraintValidatorFactory(new ConstraintValidatorFactory(null === $client ? [] : [
            NotCompromisedPasswordValidator::class => new NotCompromisedPasswordValidator($client),
        ]))->getValidator();
        $forms = Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new ValidatorExtension($validator))
            ->addExtension(new CsrfExtension($csrf))
            ->getFormFactory();
        $firewalls = $this->createStub(FirewallMap::class);
        $firewalls->method('getFirewallConfig')->willReturn($missingFirewall ? null : ($firewall ?? new FirewallConfig('main', 'fixture_checker')));
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route): string => match ($route) {
            'novora_user_center_recovery_check' => '/reset-password/check-email',
            'novora_user_center_recovery_complete' => '/reset-password/complete',
            'app_login' => '/login',
            default => throw new \LogicException('Unexpected fixture route.'),
        });
        $twig = new Environment(new ArrayLoader([
            '@NovoraUserCenter/recovery/request.html.twig' => 'request form',
            '@NovoraUserCenter/recovery/check.html.twig' => 'generic check',
            '@NovoraUserCenter/recovery/invalid.html.twig' => 'invalid link',
            '@NovoraUserCenter/recovery/complete.html.twig' => 'reset form',
        ]));
        $policy = new PasswordPolicy(checkCompromised: null !== $client);
        $accounts ??= $this->createStub(RecoveryAccountHandlerInterface::class);
        $resetTokens ??= $this->createStub(RecoveryTokenStoreInterface::class);
        $outbox = $this->createStub(RecoveryOutboxWriterInterface::class);
        $accounts->method('connection')->willReturn($this->connection);
        $resetTokens->method('connection')->willReturn($this->connection);
        $outbox->method('connection')->willReturn($this->connection);

        return new RecoveryController(
            new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']]),
            new RecoverySettings('https://example.test', 'security@example.test', 'app_login'),
            new RecoveryService(
                new RecoveryPersistence($accounts, $resetTokens, $policy, $validator, $outbox),
                new PasswordActivityRecorder(null, null, null),
            ),
            $policy,
            $forms,
            $csrf,
            $firewalls,
            $securityTokens ?? new TokenStorage(),
            $queue ?? $this->createStub(SenderInterface::class),
            $this->limiter($allowRequests),
            $this->limiter(true),
            $urls,
            $twig,
            null,
        );
    }

    private function limiter(bool $accepted): RateLimiterFactoryInterface
    {
        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('consume')->willReturn(new RateLimit(20, new \DateTimeImmutable('+1 minute'), $accepted, 20));
        $factory = $this->createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willReturn($limiter);

        return $factory;
    }

    /** @param array<string, mixed> $body */
    private function request(string $path, string $method, Session $session, array $body = []): Request
    {
        $request = Request::create($path, $method, $body);
        $request->setSession($session);

        return $request;
    }
}
