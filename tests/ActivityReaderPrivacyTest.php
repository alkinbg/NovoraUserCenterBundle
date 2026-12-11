<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityReader;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use PHPUnit\Framework\TestCase;

final class ActivityReaderPrivacyTest extends TestCase
{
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
