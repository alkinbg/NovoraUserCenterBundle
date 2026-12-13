<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityReader;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use PHPUnit\Framework\TestCase;

final class ActivityStoreTest extends TestCase
{
    private DatabaseFixture $database;
    private Connection $connection;
    private ActivityStore $store;
    private ActivityConfiguration $configuration;

    protected function setUp(): void
    {
        $this->database = new DatabaseFixture([ActivitySchema::EVENTS, ActivitySchema::PRESENCE]);
        $this->connection = $this->database->connection;
        $this->configuration = new ActivityConfiguration('source-a', ['main']);
        $schema = new ActivitySchema($this->connection);
        $schema->install();
        $schema->install();
        $this->store = new ActivityStore($this->connection, $this->configuration);
    }

    protected function tearDown(): void
    {
        $this->database->close();
    }

    public function testPresenceIsMonotonicThrottledAndCaseSensitive(): void
    {
        $this->store->touch('ABC', 1000);
        $this->store->touch('ABC', 1059);
        $this->store->touch('abc', 1020);
        $reader = new ActivityReader($this->store, $this->configuration, $this->createStub(UserDirectoryInterface::class), null);
        $records = [new UserRecord('ABC', []), new UserRecord('abc', []), new UserRecord('unknown', [])];

        self::assertSame([
            'ABC' => ['status' => 'online', 'last_seen' => 1000],
            'abc' => ['status' => 'online', 'last_seen' => 1020],
            'unknown' => ['status' => 'unknown', 'last_seen' => null],
        ], $reader->presence($records, 1059));

        $this->store->touch('ABC', 1060);
        $this->store->touch('ABC', 900);
        self::assertSame(['status' => 'offline', 'last_seen' => 1060], $reader->presence($records, 1361)['ABC']);
        self::assertSame([], $reader->presence([], 1361));
    }

    public function testSourceIsolationRetentionHistoryAndForget(): void
    {
        $now = 3000000;
        $other = new ActivityStore($this->connection, new ActivityConfiguration('source-b', ['main']));
        $this->store->record('1', ActivityType::LoginSucceeded, $now - 100);
        $this->store->record('1', ActivityType::LoginFailed, $now - 31 * 86400);
        $this->store->record('2', ActivityType::ImpersonationStarted, $now, '1');
        $this->store->touch('1', $now);
        $other->record('1', ActivityType::Logout, $now);
        $other->touch('1', $now);

        self::assertSame([['type' => 'login_succeeded', 'occurred_at' => $now - 100, 'actor_id' => null]], $this->store->history('1', $now));
        self::assertSame([['type' => 'impersonation_started', 'occurred_at' => $now, 'actor_id' => '1']], $this->store->history('2', $now));
        self::assertSame(1, $this->store->purge($now));
        self::assertSame(3, $this->store->forget('1'));
        self::assertSame([], $this->store->history('1', $now));
        self::assertSame([], $this->store->history('2', $now));
        self::assertSame([], $this->store->lastSeen(['1'], $now));
        self::assertCount(1, $other->history('1', $now));
        self::assertCount(1, $other->lastSeen(['1'], $now));
    }

    public function testHistoryExcludesFutureEventsBeforeApplyingLimit(): void
    {
        $store = new ActivityStore($this->connection, new ActivityConfiguration('source-a', ['main'], historyLimit: 2));
        foreach ([999, 1000, 1001] as $at) {
            $store->record('1', ActivityType::LoginSucceeded, $at);
        }
        self::assertSame([1000, 999], array_column($store->history('1', 1000), 'occurred_at'));
        self::assertSame([1001, 1000], array_column($store->history('1', 1001), 'occurred_at'));
    }

    public function testFuturePresenceDoesNotExposeATimestamp(): void
    {
        $this->store->touch('1', 1001);
        $reader = new ActivityReader($this->store, $this->configuration, $this->createStub(UserDirectoryInterface::class), null);
        $records = [new UserRecord('1', [])];
        self::assertSame(['status' => 'unknown', 'last_seen' => null], $reader->presence($records, 1000)['1']);
        self::assertSame(['status' => 'online', 'last_seen' => 1001], $reader->presence($records, 1001)['1']);
    }

    public function testHistoryLimitAndExpiredPresence(): void
    {
        $now = 3000000;
        $store = new ActivityStore($this->connection, new ActivityConfiguration('source-a', ['main'], historyLimit: 2));
        $store->touch('1', $now - 31 * 86400);
        for ($i = 1; $i <= 3; ++$i) {
            $store->record('1', ActivityType::LoginFailed, $now - $i);
        }

        self::assertSame([], $store->lastSeen(['1'], $now));
        self::assertSame([$now - 1, $now - 2], array_column($store->history('1', $now), 'occurred_at'));
        self::assertSame(1, $store->purge($now));
    }

    public function testWritesCannotJoinHostTransaction(): void
    {
        $this->connection->beginTransaction();

        try {
            $this->expectException(\LogicException::class);
            $this->store->touch('1', 1000);
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testReadFailureIsNotReportedAsAnEmptyHistory(): void
    {
        $this->connection->createSchemaManager()->dropTable(ActivitySchema::EVENTS);
        $this->connection->createSchemaManager()->dropTable(ActivitySchema::PRESENCE);
        $reader = new ActivityReader($this->store, $this->configuration, $this->createStub(UserDirectoryInterface::class), null);
        self::assertNull($reader->presence([new UserRecord('1', [])], 1000));
        self::assertNull($reader->history('1', 1000));
    }
}
