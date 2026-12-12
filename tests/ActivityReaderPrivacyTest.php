<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityReader;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Novora\UserCenterBundle\Directory\BatchUserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use PHPUnit\Framework\TestCase;

final class ActivityReaderPrivacyTest extends TestCase
{
    public function testBatchLookupIsExactAndHidesAllActorsOnFailure(): void
    {
        $database = new DatabaseFixture([ActivitySchema::EVENTS, ActivitySchema::PRESENCE]);
        try {
            (new ActivitySchema($database->connection))->install();
            $configuration = new ActivityConfiguration('fixture', ['main']);
            $store = new ActivityStore($database->connection, $configuration);
            foreach (['0', '01', '1', 'A', 'a', 'A', null] as $index => $actor) {
                $store->record('subject', ActivityType::LoginSucceeded, 1000 - $index, $actor);
            }
            $directory = $this->createMock(BatchUserDirectoryInterface::class);
            $directory->expects(self::never())->method('find');
            $calls = 0;
            $directory->expects(self::exactly(2))->method('visibleIds')
                ->with(['0', '01', '1', 'A', 'a'])
                ->willReturnCallback(static function () use (&$calls): array {
                    if (++$calls > 1) {
                        throw new \RuntimeException('Lookup failed.');
                    }

                    return ['0', '1', 'A'];
                });
            $reader = new ActivityReader($store, $configuration, $directory, null);
            self::assertSame(['0', null, '1', 'A', null, 'A', null], array_column($reader->history('subject', 1000) ?? [], 'actor_id'));
            self::assertSame(array_fill(0, 7, null), array_column($reader->history('subject', 1000) ?? [], 'actor_id'));
        } finally {
            $database->close();
        }
    }

    public function testHistoryOnlyDisclosesActorsVisibleThroughScopedDirectory(): void
    {
        $database = new DatabaseFixture([ActivitySchema::EVENTS, ActivitySchema::PRESENCE]);
        $connection = $database->connection;

        try {
            (new ActivitySchema($connection))->install();
            $configuration = new ActivityConfiguration('fixture', ['main']);
            $store = new ActivityStore($connection, $configuration);
            $now = time();
            foreach (['visible', 'outside', 'outside', 'lookup-failure', 'alias'] as $index => $actor) {
                $store->record('subject', ActivityType::ImpersonationStarted, $now - $index, $actor);
            }
            $directory = $this->createMock(UserDirectoryInterface::class);
            $directory->expects(self::exactly(4))->method('find')->willReturnCallback(static fn (string $id): ?UserRecord => match ($id) {
                'visible' => new UserRecord('visible', []),
                'outside' => null,
                'alias' => new UserRecord('another-id', []),
                default => throw new \RuntimeException('Synthetic lookup failure.'),
            });
            $reader = new ActivityReader($store, $configuration, $directory, null);

            self::assertSame(['visible', null, null, null, null], array_column($reader->history('subject', $now) ?? [], 'actor_id'));
            // The read-side filter does not mutate audit records or retention.
            self::assertSame(['visible', 'outside', 'outside', 'lookup-failure', 'alias'], array_column($store->history('subject', $now), 'actor_id'));
        } finally {
            $database->close();
        }
    }
}
