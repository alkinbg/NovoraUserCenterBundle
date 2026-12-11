<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Recovery\RecoveryDelivery;
use Novora\UserCenterBundle\Recovery\RecoveryDeliveryCipher;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxSchema;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxStore;
use Novora\UserCenterBundle\Recovery\RecoveryRecipient;
use Novora\UserCenterBundle\Risk\RiskSchema;
use Novora\UserCenterBundle\Session\SessionClient;
use Novora\UserCenterBundle\Session\SessionConfiguration;
use Novora\UserCenterBundle\Session\SessionSchema;
use Novora\UserCenterBundle\Session\SessionStore;
use Novora\UserCenterBundle\Tests\Fixtures\ConcurrentRecoveryAccounts;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use Novora\UserCenterBundle\Tests\Fixtures\ParallelDatabaseWorkers;
use Novora\UserCenterBundle\Tests\Fixtures\RecoveryAccount;
use Novora\UserCenterBundle\Tests\Fixtures\RecoveryToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;

require __DIR__.'/../vendor/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$database = new DatabaseFixture([
    RecoveryOutboxSchema::TABLE, 'fixture_recovery_token', 'fixture_recovery_account',
    SessionSchema::TABLE, RiskSchema::ALERTS, RiskSchema::EVENTS, ActivitySchema::EVENTS, ActivitySchema::PRESENCE,
]);
try {
    check('sqlite' !== $database->engine, 'Concurrent server database fixture required.');
    $connection = $database->connection;
    $now = time();
    (new ActivitySchema($connection))->install();
    (new RiskSchema($connection))->install();
    (new SessionSchema($connection))->install();
    (new RecoveryOutboxSchema($connection))->install();
    $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/Fixtures'], true);
    if (method_exists($configuration, 'enableNativeLazyObjects')) {
        $configuration->enableNativeLazyObjects(true);
    }
    $manager = new EntityManager($connection, $configuration);
    (new SchemaTool($manager))->createSchema([
        $manager->getClassMetadata(RecoveryAccount::class),
        $manager->getClassMetadata(RecoveryToken::class),
    ]);
    $manager->persist(new RecoveryAccount(1, ConcurrentRecoveryAccounts::EMAIL, password_hash('Synthetic-Initial-Password-5731', PASSWORD_BCRYPT, ['cost' => 4])));
    $manager->flush();
    $manager->clear();
    $activity = new ActivityStore($connection, new ActivityConfiguration('fixture', ['main']));
    $sessions = new SessionStore($connection, new SessionConfiguration('fixture', 'main'));
    $outbox = new RecoveryOutboxStore($connection, new RecoveryDeliveryCipher(base64_encode(str_repeat('k', 32)), 'fixture'), 'fixture');
    $client = new SessionClient('Chrome', 'Windows', 'Desktop');

    // Repeat actual competing insert/update paths with fresh rows, rather than
    // running sequential calls on a single connection.
    for ($round = 0; $round < 3; ++$round) {
        $activity->forget('account');
        $results = ParallelDatabaseWorkers::run('presence', $now);
        check(8 === array_sum($results), 'A presence worker failed.');
        check([$now + 7 * 60] === array_values($activity->lastSeen(['account'], $now + 7 * 60)), 'Presence lost the latest timestamp.');
        check(1 === (int) $connection->fetchOne('SELECT COUNT(*) FROM '.ActivitySchema::PRESENCE), 'Duplicate presence rows.');

        $connection->delete(RiskSchema::ALERTS, ['source' => 'fixture']);
        check(1 === array_sum(ParallelDatabaseWorkers::run('alert', $now)), 'Risk deduplication allowed multiple winners.');
        check(1 === (int) $connection->fetchOne('SELECT COUNT(*) FROM '.RiskSchema::ALERTS), 'Duplicate risk alerts.');

        $session = $sessions->register('account', $client, $now);
        check(8 === array_sum(ParallelDatabaseWorkers::run('session', $now)), 'A session worker failed.');
        check(null === $sessions->findActive($session->reference, $now + 120), 'Concurrent touch resurrected a revoked session.');
        check($now + 120 === (int) $connection->fetchOne('SELECT revoked_at FROM '.SessionSchema::TABLE.' WHERE session_ref = ?', [$session->reference]), 'Revocation was not retained.');
        $sessions->purge($now + 120);
        check(null === $sessions->findActive($session->reference, $now + 120), 'Purged session reappeared.');

        $requestId = sprintf('%032x', $round + 100);
        $connection->transactional(static function () use ($outbox, $requestId, $now): void {
            $delivery = new RecoveryDelivery(
                new RecoveryRecipient(new InMemoryUser('fixture', null), 'fixture@example.test'),
                new ResetPasswordToken(str_repeat('x', 40), new DateTimeImmutable('@'.($now + 3600)), $now),
            );
            $outbox->record($requestId, $delivery, $now + 3600, $now);
        });
        check(1 === array_sum(ParallelDatabaseWorkers::run('claim', $now)), 'Multiple workers acquired the same outbox lease.');
        check(1 === (int) $connection->fetchOne('SELECT attempts FROM '.RecoveryOutboxSchema::TABLE.' WHERE request_id = ?', [$requestId]), 'Unexpected number of claimed attempts.');
        check(null === $outbox->claim($now), 'An active lease was claimed again.');
        $replacement = $outbox->claim($now + RecoveryOutboxStore::LEASE_SECONDS);
        check(null !== $replacement && $requestId === $replacement->requestId && 2 === $replacement->attempts, 'Expired lease was not reclaimed.');
        check($outbox->complete($replacement), 'Replacement lease could not acknowledge.');
        printf("Round %d: presence, risk deduplication, session revocation and outbox claim passed (8 processes each).\n", $round + 1);
    }

    $now = time();
    check(1 === array_sum(ParallelDatabaseWorkers::run('issue', $now)), 'Concurrent recovery minted multiple tokens.');
    check(1 === (int) $connection->fetchOne('SELECT COUNT(*) FROM fixture_recovery_token'), 'Unexpected number of stored tokens.');
    check(1 === (int) $connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE.' WHERE payload IS NOT NULL'), 'Unexpected number of delivery payloads.');
    check(5 === (int) $connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE.' WHERE request_id = ? OR request_id IN (?, ?, ?, ?)', [str_repeat('a', 32), sprintf('%032x', 1), sprintf('%032x', 3), sprintf('%032x', 5), sprintf('%032x', 7)]), 'Recovery receipts did not deduplicate replayed requests.');

    $results = ParallelDatabaseWorkers::run('redeem', $now);
    check(1 === array_sum($results), 'Concurrent redemption was not single-use.');
    $winner = array_search(1, $results, true);
    check(is_int($winner), 'Missing winning credential write.');
    check(0 === (int) $connection->fetchOne('SELECT COUNT(*) FROM fixture_recovery_token'), 'Consumed token remains.');
    check(password_verify(ConcurrentRecoveryAccounts::password($winner), (string) $connection->fetchOne('SELECT password_hash FROM fixture_recovery_account WHERE id = 1')), 'Losing redemption overwrote the winner.');
    echo "Recovery: concurrent mixed issuance/replay and single-use redemption passed (8 processes each, host row lock).\n";
    $manager->close();
} finally {
    $database->close();
}
