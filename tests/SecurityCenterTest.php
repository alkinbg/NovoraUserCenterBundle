<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Novora\UserCenterBundle\Directory\DirectoryAccess;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryPage;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Risk\RiskConfiguration;
use Novora\UserCenterBundle\Risk\RiskEventType;
use Novora\UserCenterBundle\Risk\RiskFinding;
use Novora\UserCenterBundle\Risk\RiskObservation;
use Novora\UserCenterBundle\Risk\RiskSchema;
use Novora\UserCenterBundle\Risk\RiskStore;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterAccess;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterController;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterFilter;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterReader;
use Novora\UserCenterBundle\Session\SessionAccessPolicyInterface;
use Novora\UserCenterBundle\Session\SessionAdminAccess;
use Novora\UserCenterBundle\Session\SessionClient;
use Novora\UserCenterBundle\Session\SessionConfiguration;
use Novora\UserCenterBundle\Session\SessionSchema;
use Novora\UserCenterBundle\Session\SessionStore;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class SecurityCenterTest extends TestCase
{
    private const int NOW = 3000000;
    private const array BASE_ROLES = ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_SECURITY'];
    private const array ALL_ROLES = [...self::BASE_ROLES, 'ROLE_USER_CENTER_ACTIVITY', 'ROLE_USER_CENTER_RISK', 'ROLE_USER_CENTER_SESSIONS_VIEW'];

    private DatabaseFixture $database;
    private Connection $connection;
    private ActivityStore $activity;
    private RiskStore $risk;
    private SessionStore $sessions;
    private DirectoryConfiguration $configuration;

    protected function setUp(): void
    {
        $this->database = new DatabaseFixture([SessionSchema::TABLE, RiskSchema::ALERTS, RiskSchema::EVENTS, ActivitySchema::EVENTS, ActivitySchema::PRESENCE]);
        $this->connection = $this->database->connection;
        (new ActivitySchema($this->connection))->install();
        (new RiskSchema($this->connection))->install();
        (new SessionSchema($this->connection))->install();
        $this->activity = new ActivityStore($this->connection, new ActivityConfiguration('fixture', ['main'], retentionDays: 2));
        $this->risk = new RiskStore($this->connection, new RiskConfiguration('fixture', ['main'], 2));
        $this->sessions = new SessionStore($this->connection, new SessionConfiguration('fixture', 'main'));
        $this->configuration = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'name' => ['label' => 'Name'],
            'enabled' => ['label' => 'Enabled', 'type' => 'boolean'],
        ], statusColumn: 'enabled');
    }

    protected function tearDown(): void
    {
        $this->database->close();
    }

    public function testOverviewUsesSourceRetentionTimeAndSeverityBounds(): void
    {
        $now = self::NOW;
        $subject = ActivityIdentity::key('1');
        $otherSubject = ActivityIdentity::key('2');
        $scope = str_repeat('a', 64);
        $this->activity->record('1', ActivityType::LoginSucceeded, $now - 100);
        $this->activity->record('2', ActivityType::LoginFailed, $now - 200);
        $this->activity->record('1', ActivityType::LoginFailed, $now - 3 * 86400);
        $this->activity->record('1', ActivityType::LoginFailed, $now + 1);
        $this->activity->touch('1', $now - 20);
        $this->activity->touch('2', $now - 301);
        $this->activity->touch('3', $now + 1);
        $foreignActivity = new ActivityStore($this->connection, new ActivityConfiguration('foreign', ['main']));
        $foreignActivity->record('1', ActivityType::LoginFailed, $now);
        $foreignActivity->touch('1', $now);
        $this->risk->record(new RiskObservation(RiskEventType::LoginSucceeded, $now - 100, $subject));
        $this->risk->record(new RiskObservation(RiskEventType::LoginFailed, $now - 200, $otherSubject));
        $this->risk->record(new RiskObservation(RiskEventType::RecoveryRequested, $now - 10));
        $this->risk->record(new RiskObservation(RiskEventType::LoginFailed, $now - 3 * 86400, $subject));
        $this->risk->record(new RiskObservation(RiskEventType::LoginFailed, $now + 1, $subject));
        $this->risk->alert(new RiskFinding('fixture_high', 70, $scope, $subject, 300), $now - 200);
        $this->risk->alert(new RiskFinding('fixture_medium', 69, $scope, $otherSubject, 300), $now - 100);
        $this->risk->alert(new RiskFinding('fixture_low', 39, $scope, null, 300), $now - 50);
        $this->risk->alert(new RiskFinding('fixture_old', 100, $scope, $subject, 300), $now - 3 * 86400);
        $this->risk->alert(new RiskFinding('fixture_future', 100, $scope, $subject, 300), $now + 1);
        $foreignRisk = new RiskStore($this->connection, new RiskConfiguration('foreign', ['main']));
        $foreignRisk->alert(new RiskFinding('fixture_foreign', 100, $scope, $subject, 300), $now);
        $foreignRisk->record(new RiskObservation(RiskEventType::LoginFailed, $now, $subject));

        $client = new SessionClient('Chrome', 'Windows', 'Desktop');
        $this->sessions->register('1', $client, $now - 60);
        $this->sessions->register('1', $client, $now - 50);
        $revoked = $this->sessions->register('2', $client, $now - 40);
        $this->sessions->end($revoked->reference, $now - 30);
        $this->sessions->register('2', $client, $now - 3600);
        $this->sessions->register('3', $client, $now + 1);
        $foreignSessions = new SessionStore($this->connection, new SessionConfiguration('foreign', 'main'));
        $foreignSessions->register('1', $client, $now);

        $filter = SecurityCenterFilter::fromInput(['period' => '30d', 'severity' => 'high']);
        $data = $this->reader(self::ALL_ROLES, $this->directory())->read($filter, null, $now);
        self::assertSame(['total' => 12, 'active' => 9, 'disabled' => 3], $data['accounts']['data']);
        self::assertSame(1, $data['activity']['data']['online']);
        self::assertSame($now - 2 * 86400, $data['activity']['data']['since']);
        self::assertSame(1, $data['activity']['data']['counts']['login_succeeded']);
        self::assertSame(1, $data['activity']['data']['counts']['login_failed']);
        self::assertCount(1, $data['activity']['data']['recent']);
        self::assertSame(['sessions' => 2, 'subjects' => 1], $data['sessions']['data']);
        $risk = $data['risk']['data'];
        self::assertSame($now - 2 * 86400, $risk['since']);
        self::assertSame([1, 1, 1], [$risk['success'], $risk['failure'], $risk['recovery']]);
        self::assertSame([1, 1, 1], [$risk['high'], $risk['medium'], $risk['low']]);
        self::assertSame(['fixture_high'], array_column($risk['alerts'], 'detector'));
        self::assertSame('high', $risk['alerts'][0]['severity']);
        self::assertTrue($risk['alerts'][0]['account_linked']);
        self::assertStringNotContainsString($subject, json_encode($data, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($scope, json_encode($data, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($revoked->reference, json_encode($data, JSON_THROW_ON_ERROR));

        $account = new UserRecord('2', ['name' => 'Viewer', 'enabled' => false]);
        $targetData = $this->reader(self::ALL_ROLES, $this->directory(), sessionPolicy: true)->read(
            SecurityCenterFilter::fromInput(['id' => '2']),
            $account,
            $now,
        );
        self::assertSame(['total' => 1, 'active' => 0, 'disabled' => 1], $targetData['accounts']['data']);
        self::assertSame(0, $targetData['activity']['data']['online']);
        self::assertSame(['login_failed' => 1], $targetData['activity']['data']['counts']);
        self::assertSame(['sessions' => 0, 'subjects' => 0], $targetData['sessions']['data']);
        self::assertSame(['fixture_medium'], array_column($targetData['risk']['data']['alerts'], 'detector'));
        self::assertSame(0, $targetData['risk']['data']['recovery']);
    }

    public function testUnauthorizedSectionsAreNotReadAndUnavailableIsNotZero(): void
    {
        $this->connection->executeStatement('DROP TABLE novora_uc_risk_alerts');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Novora security center section unavailable.', self::callback(static fn (array $context): bool => 'risk' === $context['section'] && ['section', 'exception_type'] === array_keys($context)));
        $data = $this->reader(self::BASE_ROLES, $this->directory(), $logger)->read(SecurityCenterFilter::fromInput([]), null, self::NOW);
        self::assertTrue($data['accounts']['available']);
        self::assertNull($data['activity']);
        self::assertNull($data['risk']);
        self::assertNull($data['sessions']);
        $data = $this->reader([...self::BASE_ROLES, 'ROLE_USER_CENTER_RISK'], $this->directory(), $logger)->read(SecurityCenterFilter::fromInput([]), null, self::NOW);
        self::assertSame(['available' => false, 'data' => []], $data['risk']);
        self::assertTrue($data['accounts']['available']);
    }

    public function testAccountSessionSummaryRequiresObjectPolicy(): void
    {
        $target = new UserRecord('1', ['enabled' => true]);
        $filter = SecurityCenterFilter::fromInput(['id' => '1']);
        $data = $this->reader(self::ALL_ROLES, $this->directory())->read($filter, $target, self::NOW);
        self::assertNull($data['sessions']);
        self::assertTrue($data['activity']['available']);
        self::assertTrue($data['risk']['available']);
    }

    public function testDisabledTelemetryDoesNotRequireDatabaseTables(): void
    {
        $directory = $this->directory();
        $access = $this->access(self::ALL_ROLES);
        $reader = new SecurityCenterReader($this->configuration, $directory, $access, null, null, null, 10, null);
        $data = $reader->read(SecurityCenterFilter::fromInput([]), null, self::NOW);
        self::assertTrue($data['accounts']['available']);
        self::assertNull($data['activity']);
        self::assertNull($data['risk']);
        self::assertNull($data['sessions']);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function deniedRoles(): iterable
    {
        yield 'anonymous' => [[]];
        yield 'directory-only' => [['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN']];
        yield 'security-only' => [['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_SECURITY']];
        yield 'remember-me' => [['ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_SECURITY']];
        yield 'impersonation' => [[...self::ALL_ROLES, 'IS_IMPERSONATOR']];
    }

    #[DataProvider('deniedRoles')]
    public function testDeniedControllerNeverReadsDirectory(array $roles): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::never())->method('find');
        $directory->expects(self::never())->method('search');
        $controller = $this->controller($roles, $directory);
        $this->expectException(AccessDeniedException::class);

        $controller->index(Request::create('/admin/security?id=1'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidQueries(): iterable
    {
        yield ['?id[]=1'];
        yield ['?period=365d'];
        yield ['?severity[]=high'];
        yield ['?severity=critical'];
        yield ['?unknown=1'];
        yield ['?id='];
        yield ['?id=%00'];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidFilterNeverReadsDirectory(string $query): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::never())->method('find');
        $directory->expects(self::never())->method('search');
        $this->expectException(BadRequestHttpException::class);

        $this->controller(self::ALL_ROLES, $directory)->index(Request::create('/admin/security'.$query));
    }

    public function testScopedLookupAndPrivateResponse(): void
    {
        $directory = $this->createStub(UserDirectoryInterface::class);
        $directory->method('find')->willReturn(new UserRecord('2', ['enabled' => true]));
        $response = $this->controller(self::ALL_ROLES, $directory)->index(Request::create('/admin/security?id=2&period=7d'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1', $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));

        $this->expectException(NotFoundHttpException::class);

        $this->controller(self::ALL_ROLES, $directory)->index(Request::create('/admin/security?id=1'));
    }

    public function testMissingDirectoryTargetIsNotDisclosed(): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->method('find')->willReturn(null);
        $directory->expects(self::never())->method('search');
        $this->expectException(NotFoundHttpException::class);

        $this->controller(self::ALL_ROLES, $directory)->index(Request::create('/admin/security?id=missing'));
    }

    private function directory(): UserDirectoryInterface
    {
        $directory = $this->createStub(UserDirectoryInterface::class);
        $directory->method('search')->willReturnCallback(static fn (DirectoryQuery $query): DirectoryPage => new DirectoryPage([], match ($query->enabled) {
            true => 9,
            false => 3,
            null => 12,
        }, 1, $query->pageSize));

        return $directory;
    }

    /** @param list<string> $roles */
    private function access(array $roles, bool $sessionPolicy = false): SecurityCenterAccess
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => in_array($attribute, $roles, true));
        $access = new DirectoryAccess($this->configuration, $authorization);
        $admin = null;
        if ($sessionPolicy) {
            $tokens = new TokenStorage();
            $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null), 'main', ['ROLE_USER']));
            $policy = $this->createStub(SessionAccessPolicyInterface::class);
            $policy->method('canView')->willReturn(true);
            $admin = new SessionAdminAccess(new AccountActions($access, $authorization, $tokens, null, null), $authorization, $policy);
        }

        return new SecurityCenterAccess($access, $authorization, $admin);
    }

    /** @param list<string> $roles */
    private function reader(array $roles, UserDirectoryInterface $directory, ?LoggerInterface $logger = null, bool $sessionPolicy = false): SecurityCenterReader
    {
        return new SecurityCenterReader($this->configuration, $directory, $this->access($roles, $sessionPolicy), $this->activity, $this->risk, $this->sessions, 1, $logger);
    }

    /** @param list<string> $roles */
    private function controller(array $roles, UserDirectoryInterface $directory): SecurityCenterController
    {
        return new SecurityCenterController($this->configuration, $this->access($roles), $this->reader($roles, $directory), $directory, 1, new Environment(new ArrayLoader([
            '@NovoraUserCenter/security_center/index.html.twig' => '{{ sections.accounts.data.total }}',
        ])));
    }
}
