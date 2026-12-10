<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\DriverManager;
use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityIdentityResolverInterface;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Lifecycle\LifecycleActivityRecorder;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class LifecycleActivityRecorderTest extends TestCase
{
    public function testCommittedOperationsRecordMappedActorAndStableSubjectOnly(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        try {
            (new ActivitySchema($connection))->install();
            $store = new ActivityStore($connection, new ActivityConfiguration('fixture', ['main']));
            $identities = $this->createStub(ActivityIdentityResolverInterface::class);
            $identities->method('resolve')->willReturn('admin-id');
            $recorder = new LifecycleActivityRecorder($store, $identities, null);
            foreach (LifecycleOperation::cases() as $operation) {
                $recorder->record(new InMemoryUser('admin', null), $operation, 'account-id');
            }
            $history = $store->history('account-id', time());
            $types = array_column($history, 'type');
            sort($types);
            self::assertSame(['account_created', 'account_deleted', 'account_disabled', 'account_enabled', 'roles_changed'], $types);
            self::assertSame(array_fill(0, 5, 'admin-id'), array_column($history, 'actor_id'));
        } finally {
            $connection->close();
        }
    }
}
