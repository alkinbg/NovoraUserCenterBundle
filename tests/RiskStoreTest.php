<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Novora\UserCenterBundle\Risk\ImpossibleTravelDetector;
use Novora\UserCenterBundle\Risk\NewContextDetector;
use Novora\UserCenterBundle\Risk\RiskConfiguration;
use Novora\UserCenterBundle\Risk\RiskContext;
use Novora\UserCenterBundle\Risk\RiskDetectorInterface;
use Novora\UserCenterBundle\Risk\RiskEventType;
use Novora\UserCenterBundle\Risk\RiskFinding;
use Novora\UserCenterBundle\Risk\RiskHistoryInterface;
use Novora\UserCenterBundle\Risk\RiskKeys;
use Novora\UserCenterBundle\Risk\RiskLocation;
use Novora\UserCenterBundle\Risk\RiskMonitor;
use Novora\UserCenterBundle\Risk\RiskObservation;
use Novora\UserCenterBundle\Risk\RiskSchema;
use Novora\UserCenterBundle\Risk\RiskScope;
use Novora\UserCenterBundle\Risk\RiskStore;
use Novora\UserCenterBundle\Risk\ThresholdDetector;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RiskStoreTest extends TestCase
{
    private const int NOW = 3000000;

    private DatabaseFixture $database;
    private Connection $connection;
    private RiskConfiguration $configuration;
    private RiskKeys $keys;
    private RiskStore $store;

    protected function setUp(): void
    {
        $this->database = new DatabaseFixture([RiskSchema::ALERTS, RiskSchema::EVENTS]);
        $this->connection = $this->database->connection;
        $this->configuration = new RiskConfiguration('fixture', ['main'], 2);
        $this->keys = new RiskKeys($this->configuration, str_repeat('fixture-', 8));
        $schema = new RiskSchema($this->connection);
        $schema->install();
        $schema->install();
        $this->store = new RiskStore($this->connection, $this->configuration);
    }

    protected function tearDown(): void
    {
        $this->database->close();
    }

    public function testBruteForceCorrelatesKnownAccountAcrossClientsAndDeduplicatesAlerts(): void
    {
        $monitor = new RiskMonitor($this->store, [
            new ThresholdDetector('brute_force', RiskEventType::LoginFailed, RiskScope::Target, 3, 300, 65),
        ], null);
        $monitor->observe($this->failure('Account-A', '192.0.2.1', self::NOW));
        $monitor->observe($this->failure('Account-A', '192.0.2.2', self::NOW + 1));
        $monitor->observe($this->failure('account-a', '192.0.2.3', self::NOW + 2));
        self::assertSame([], $this->store->recentAlerts(self::NOW + 2));
        $monitor->observe($this->failure('Account-A', '192.0.2.3', self::NOW + 3));
        $monitor->observe($this->failure('Account-A', '192.0.2.4', self::NOW + 4));

        $alerts = $this->store->recentAlerts(self::NOW + 4, subjectId: 'Account-A');
        self::assertCount(1, $alerts);
        self::assertSame('brute_force', $alerts[0]['detector']);
        self::assertSame(65, $alerts[0]['score']);
        self::assertSame(3, $alerts[0]['observed']);
        self::assertSame(3, $alerts[0]['threshold']);
        self::assertSame([], $this->store->recentAlerts(self::NOW + 4, subjectId: 'account-a'));
    }

    public function testSprayingCountsDistinctTargetsAndDoesNotAttributeNetworkAlertToVictim(): void
    {
        $monitor = new RiskMonitor($this->store, [
            new ThresholdDetector('password_spraying', RiskEventType::LoginFailed, RiskScope::Client, 3, 600, 75, true),
            new ThresholdDetector('failed_client', RiskEventType::LoginFailed, RiskScope::Client, 5, 600, 60),
        ], null);
        $ip = '192.0.2.1';
        for ($i = 0; $i < 4; ++$i) {
            $monitor->observe($this->failure('1', $ip, self::NOW + $i));
        }
        self::assertSame([], $this->store->recentAlerts(self::NOW + 3));

        $monitor->observe(new RiskObservation(RiskEventType::LoginFailed, self::NOW + 4, targetKey: $this->keys->target(null, 'Unknown@example.test'), clientKey: $this->keys->client($ip)));
        $monitor->observe(new RiskObservation(RiskEventType::LoginFailed, self::NOW + 5, targetKey: $this->keys->target(null, ' unknown@example.test '), clientKey: $this->keys->client($ip)));
        self::assertSame(['failed_client'], array_column($this->store->recentAlerts(self::NOW + 5), 'detector'));
        $monitor->observe($this->failure('2', '192.0.2.2', self::NOW + 6));
        self::assertCount(1, $this->store->recentAlerts(self::NOW + 6));
        $monitor->observe($this->failure('2', $ip, self::NOW + 7));

        $alerts = $this->store->recentAlerts(self::NOW + 7);
        self::assertSame(['password_spraying', 'failed_client'], array_column($alerts, 'detector'));
        self::assertSame(3, $alerts[0]['observed']);
        self::assertSame([null, null], array_column($alerts, 'subject_key'));
        self::assertSame([], $this->store->recentAlerts(self::NOW + 7, subjectId: '2'));
    }

    public function testRecoveryAbuseByClientAndSubmittedTargetIsIndependentOfLoginFailure(): void
    {
        $monitor = new RiskMonitor($this->store, [
            new ThresholdDetector('recovery_requests', RiskEventType::RecoveryRequested, RiskScope::Client, 3, 300, 55),
            new ThresholdDetector('recovery_target', RiskEventType::RecoveryRequested, RiskScope::Target, 3, 300, 55),
        ], null);
        $ip = '192.0.2.1';
        $target = $this->keys->target(null, 'fixture@example.test');
        $monitor->observe($this->failure('1', $ip, self::NOW));
        $monitor->observe(new RiskObservation(RiskEventType::RecoveryRequested, self::NOW, targetKey: $target, clientKey: $this->keys->client($ip)));
        $monitor->observe(new RiskObservation(RiskEventType::RecoveryRequested, self::NOW + 1, targetKey: $target, clientKey: $this->keys->client('192.0.2.2')));
        self::assertSame([], $this->store->recentAlerts(self::NOW + 1));
        $monitor->observe(new RiskObservation(RiskEventType::RecoveryRequested, self::NOW + 2, targetKey: $target, clientKey: $this->keys->client($ip)));
        self::assertSame(['recovery_target'], array_column($this->store->recentAlerts(self::NOW + 2), 'detector'));
        $monitor->observe(new RiskObservation(RiskEventType::RecoveryRequested, self::NOW + 3, targetKey: $this->keys->target(null, 'different@example.test'), clientKey: $this->keys->client($ip)));
        self::assertSame(['recovery_requests', 'recovery_target'], array_column($this->store->recentAlerts(self::NOW + 3), 'detector'));
    }

    public function testNewCountryClientAndImpossibleTravelRequirePriorKnownContext(): void
    {
        $monitor = new RiskMonitor($this->store, [
            new NewContextDetector($this->configuration, RiskContext::ClientProfile, 35),
            new NewContextDetector($this->configuration, RiskContext::Country, 50),
            new ImpossibleTravelDetector(),
        ], null);
        $subject = ActivityIdentity::key('1');
        $sofia = new RiskLocation('BG', 42.6977, 23.3219, 25);
        $newYork = new RiskLocation('US', 40.7128, -74.006, 25);
        $desktop = $this->keys->profile('Chrome desktop');
        $mobile = $this->keys->profile('Firefox mobile');

        $monitor->observe(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW - 60, $subject));
        $monitor->observe(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW, $subject, clientKey: $this->keys->client('192.0.2.1'), clientProfile: $desktop, location: $sofia));
        self::assertSame([], $this->store->recentAlerts(self::NOW));
        $monitor->observe(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW + 3600, $subject, clientKey: $this->keys->client('192.0.2.2'), clientProfile: $mobile, location: $newYork));

        $alerts = $this->store->recentAlerts(self::NOW + 3600, subjectId: '1');
        $byCode = array_column($alerts, null, 'detector');
        self::assertCount(3, $alerts);
        self::assertSame('US', $byCode['new_country']['country']);
        self::assertSame('BG', $byCode['impossible_travel']['previous_country']);
        self::assertSame('US', $byCode['impossible_travel']['country']);
        self::assertGreaterThan(900, $byCode['impossible_travel']['observed']);
        self::assertSame(900, $byCode['impossible_travel']['threshold']);
        $monitor->observe(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW + 3700, $subject, clientKey: $this->keys->client('192.0.2.2'), clientProfile: $mobile, location: $newYork));
        self::assertCount(3, $this->store->recentAlerts(self::NOW + 3700));
        self::assertEquals($newYork, $this->store->lastLogin($subject, self::NOW, self::NOW + 3700)?->location);
    }

    public function testTravelSkipsUncertainLocationsSameNetworkAndPlausibleMovement(): void
    {
        $detector = new ImpossibleTravelDetector();
        $subject = ActivityIdentity::key('1');
        $ip = $this->keys->client('192.0.2.1');
        $otherIp = $this->keys->client('192.0.2.2');
        $sofia = new RiskLocation('BG', 42.7, 23.3, 20);
        $paris = new RiskLocation('FR', 48.9, 2.4, 20);
        $this->store->record(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW, $subject, clientKey: $ip, location: $sofia));

        self::assertNull($detector->detect(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW + 60, $subject, clientKey: $otherIp, location: new RiskLocation('FR')), $this->store));
        self::assertNull($detector->detect(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW + 60, $subject, clientKey: $ip, location: $paris), $this->store));
        self::assertNull($detector->detect(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW + 8 * 3600, $subject, clientKey: $otherIp, location: $paris), $this->store));
        self::assertNull($detector->detect(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW + 60, $subject, clientKey: $otherIp, location: new RiskLocation('FR', 48.9, 2.4, 3000)), $this->store));

        $this->store->record(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW + 120, $subject, clientKey: $otherIp));
        self::assertNull($detector->detect(new RiskObservation(RiskEventType::LoginSucceeded, self::NOW + 180, $subject, clientKey: $otherIp, location: $paris), $this->store));
    }

    public function testRetentionWindowFutureEventsAndSourceIsolation(): void
    {
        $target = $this->keys->target('1', null);
        self::assertNotNull($target);
        $otherStore = new RiskStore($this->connection, new RiskConfiguration('other', ['main'], 2));
        $past = $this->failure('1', '192.0.2.1', self::NOW - 3 * 86400);
        $current = $this->failure('1', '192.0.2.1', self::NOW);
        $future = $this->failure('1', '192.0.2.1', self::NOW + 100);
        $this->store->record($past);
        $this->store->record($current);
        $this->store->record($future);
        $otherStore->record($current);
        self::assertSame(1, $this->store->count(RiskEventType::LoginFailed, RiskScope::Target, $target, 1, self::NOW));
        self::assertSame(0, $this->store->count(RiskEventType::LoginFailed, RiskScope::Target, $target, self::NOW + 1, self::NOW + 99));

        $finding = new RiskFinding('fixture', 25, $target, ActivityIdentity::key('1'), 300);
        self::assertTrue($this->store->alert($finding, self::NOW - 3 * 86400));
        self::assertTrue($this->store->alert($finding, self::NOW));
        self::assertFalse($this->store->alert($finding, self::NOW + 1));
        self::assertTrue($otherStore->alert($finding, self::NOW));
        self::assertCount(1, $this->store->recentAlerts(self::NOW));
        self::assertSame(2, $this->store->purge(self::NOW));
        self::assertSame(3, $this->store->forget('1'));
        self::assertSame([], $this->store->recentAlerts(self::NOW));
        self::assertCount(1, $otherStore->recentAlerts(self::NOW));
        self::assertSame(1, $otherStore->count(RiskEventType::LoginFailed, RiskScope::Target, $target, 1, self::NOW));
    }

    public function testCustomDetectorFailureDoesNotPreventObservationOrOtherDetectors(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Novora risk detector failed.', ['exception_type' => \RuntimeException::class]);
        $broken = new class implements RiskDetectorInterface {
            public function detect(RiskObservation $event, RiskHistoryInterface $history): ?RiskFinding
            {
                throw new \RuntimeException('Do not log this fixture payload.');
            }
        };
        $custom = new class implements RiskDetectorInterface {
            public function detect(RiskObservation $event, RiskHistoryInterface $history): ?RiskFinding
            {
                return new RiskFinding('custom_fixture', 10, str_repeat('a', 64), $event->subjectKey, 300);
            }
        };
        $monitor = new RiskMonitor($this->store, [$broken, $custom], $logger);
        $monitor->observe($this->failure('1', '192.0.2.1', self::NOW));
        self::assertSame(['custom_fixture'], array_column($this->store->recentAlerts(self::NOW), 'detector'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM novora_uc_risk_events'));
    }

    public function testStorageFailureIsBestEffortAndSanitized(): void
    {
        $this->connection->executeStatement('DROP TABLE novora_uc_risk_events');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Novora risk observation failed.', self::callback(static fn (array $context): bool => ['exception_type'] === array_keys($context)));
        (new RiskMonitor($this->store, [], $logger))->observe($this->failure('1', '192.0.2.1', self::NOW));
    }

    private function failure(string $id, string $ip, int $now): RiskObservation
    {
        return new RiskObservation(RiskEventType::LoginFailed, $now, ActivityIdentity::key($id), $this->keys->target($id, null), $this->keys->client($ip));
    }
}
