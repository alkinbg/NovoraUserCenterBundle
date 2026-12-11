<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Novora\UserCenterBundle\Recovery\RecoveryDeliveryCipher;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxSchema;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxStore;
use Novora\UserCenterBundle\Recovery\RecoveryPersistence;
use Novora\UserCenterBundle\Recovery\RecoveryRequest;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use Novora\UserCenterBundle\Recovery\SymfonyCastsRecoveryTokenStore;
use Novora\UserCenterBundle\Risk\RiskConfiguration;
use Novora\UserCenterBundle\Risk\RiskFinding;
use Novora\UserCenterBundle\Risk\RiskStore;
use Novora\UserCenterBundle\Session\SessionConfiguration;
use Novora\UserCenterBundle\Session\SessionStore;
use Novora\UserCenterBundle\Tests\Fixtures\ConcurrentRecoveryAccounts;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use Novora\UserCenterBundle\Tests\Fixtures\RecoveryToken;
use Symfony\Component\Validator\Validation;

require __DIR__.'/../vendor/autoload.php';

try {
    $scenario = $argv[1] ?? '';
    $worker = (int) ($argv[2] ?? -1);
    $now = (int) ($argv[3] ?? 0);
    $engine = getenv('NOVORA_TEST_DATABASE') ?: 'sqlite';
    if ('sqlite' === $engine || $worker < 0 || $worker > 15 || $now < 1) {
        throw new LogicException('Server fixture required.');
    }
    $connection = DatabaseFixture::connect($engine);
    $connection->fetchOne('SELECT 1');
    $cipher = new RecoveryDeliveryCipher(base64_encode(str_repeat('k', 32)), 'fixture');
    $outbox = new RecoveryOutboxStore($connection, $cipher, 'fixture');
    $sessions = new SessionStore($connection, new SessionConfiguration('fixture', 'main'));
    $session = null;
    $service = null;
    $token = null;
    if ('session' === $scenario) {
        $reference = $connection->fetchOne('SELECT session_ref FROM novora_uc_sessions');
        $session = is_string($reference) ? $sessions->findActive($reference, $now) : null;
        if (null === $session) {
            throw new LogicException('Missing active session fixture.');
        }
    }
    if (in_array($scenario, ['issue', 'redeem'], true)) {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/Fixtures'], true);
        if (method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $manager = new EntityManager($connection, $configuration);
        $tokens = new SymfonyCastsRecoveryTokenStore($manager->getRepository(RecoveryToken::class), str_repeat('fixture-secret-', 4), 3600, 300);
        $service = new RecoveryService(
            new RecoveryPersistence(new ConcurrentRecoveryAccounts($manager), $tokens, new PasswordPolicy(), Validation::createValidator(), $outbox),
            new PasswordActivityRecorder(null, null, null),
        );
        if ('redeem' === $scenario) {
            $row = $connection->fetchAssociative('SELECT request_id, payload FROM '.RecoveryOutboxSchema::TABLE.' WHERE payload IS NOT NULL');
            $token = false === $row ? null : $cipher->open($row['request_id'], $row['payload'])?->token;
            if (null === $token) {
                throw new LogicException('Missing recovery token fixture.');
            }
        }
    }

    echo "ready\n";
    fflush(STDOUT);
    if ("\n" !== fgets(STDIN)) {
        throw new LogicException('Fixture barrier was not released.');
    }

    $result = match ($scenario) {
        'presence' => (static function () use ($connection, $now, $worker): bool {
            (new ActivityStore($connection, new ActivityConfiguration('fixture', ['main'])))->touch('account', $now + 60 * $worker);

            return true;
        })(),
        'alert' => (new RiskStore($connection, new RiskConfiguration('fixture', ['main'])))->alert(
            new RiskFinding('fixture_race', 65, str_repeat('a', 64), null, 300),
            $now,
        ),
        'session' => (static function () use ($sessions, $session, $now, $worker): bool {
            if (0 === $worker % 2) {
                $sessions->end($session->reference, $now + 120);
            } else {
                $sessions->touch($session, $now + 60);
            }

            return true;
        })(),
        'claim' => null !== $outbox->claim($now),
        'issue' => null !== $service->issueRequest(new RecoveryRequest(ConcurrentRecoveryAccounts::EMAIL, 0 === $worker % 2 ? str_repeat('a', 32) : sprintf('%032x', $worker), $now)),
        'redeem' => $service->complete($token, ConcurrentRecoveryAccounts::password($worker)),
        default => throw new LogicException('Unknown worker scenario.'),
    };
    echo (int) $result, "\n";
    $connection->close();
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class."\n");
    exit(1);
}
