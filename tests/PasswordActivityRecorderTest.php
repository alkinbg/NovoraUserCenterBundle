<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityIdentityResolverInterface;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordOperation;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

final class PasswordActivityRecorderTest extends TestCase
{
    public function testResetStagesAreSeparateAndOnlyRetainedChangesCount(): void
    {
        $database = new DatabaseFixture([ActivitySchema::EVENTS, ActivitySchema::PRESENCE]);
        $connection = $database->connection;

        try {
            (new ActivitySchema($connection))->install();
            $configuration = new ActivityConfiguration('test-source', ['main']);
            $store = new ActivityStore($connection, $configuration);
            $identities = $this->createStub(ActivityIdentityResolverInterface::class);
            $identities->method('resolve')->willReturnCallback(static fn (UserInterface $user): ?string => match ($user->getUserIdentifier()) {
                'viewer' => '2',
                'admin' => '1',
                default => null,
            });
            $recorder = new PasswordActivityRecorder($store, $identities, null);
            $viewer = new InMemoryUser('viewer', null);
            $admin = new InMemoryUser('admin', null);
            $unknown = new InMemoryUser('unknown', null);
            $now = time();
            $store->record('2', ActivityType::PasswordChanged, $now - 31 * 86400);
            $store->record('2', ActivityType::PasswordResetRequested, $now - 31 * 86400);
            $recorder->record($unknown, PasswordOperation::ResetRequested);
            $recorder->record($viewer, PasswordOperation::ResetRequested);
            $recorder->record($viewer, PasswordOperation::ResetRequested);
            $recorder->record($viewer, PasswordOperation::ResetIssued);

            self::assertSame(['last_changed' => null, 'reset_requests' => 2, 'reset_issued' => 1, 'reset_completed' => 0], $store->passwordSummary('2', time()));

            $recorder->record($viewer, PasswordOperation::AdminChanged);
            $recorder->record($viewer, PasswordOperation::ResetCompleted);
            $recorder->record($viewer, PasswordOperation::AdminChanged, $admin);
            $summary = $store->passwordSummary('2', time());
            self::assertNotNull($summary['last_changed']);
            self::assertGreaterThanOrEqual($now, $summary['last_changed']);
            self::assertSame(1, $summary['reset_completed']);
            self::assertCount(5, $store->history('2', time()));
            self::assertSame([], $store->history('unknown', time()));
            self::assertSame(0, $store->passwordSummary('1', time())['reset_completed']);
        } finally {
            $database->close();
        }
    }

    public function testDisabledActivityIsANoOp(): void
    {
        $identities = $this->createMock(ActivityIdentityResolverInterface::class);
        $identities->expects(self::never())->method('resolve');

        (new PasswordActivityRecorder(null, $identities, null))->record(new InMemoryUser('viewer', null), PasswordOperation::Changed);
    }
}
