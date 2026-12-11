<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Novora\UserCenterBundle\Recovery\RecoveryAccountHandlerInterface;
use Novora\UserCenterBundle\Recovery\RecoveryDelivery;
use Novora\UserCenterBundle\Recovery\RecoveryDeliveryCipher;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxSchema;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxStore;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxWriterInterface;
use Novora\UserCenterBundle\Recovery\RecoveryPersistence;
use Novora\UserCenterBundle\Recovery\RecoveryRecipient;
use Novora\UserCenterBundle\Recovery\RecoveryRequest;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use Novora\UserCenterBundle\Recovery\SymfonyCastsRecoveryTokenStore;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use Novora\UserCenterBundle\Tests\Fixtures\RecoveryAccount;
use Novora\UserCenterBundle\Tests\Fixtures\RecoveryToken;
use Novora\UserCenterBundle\Tests\Fixtures\RecoveryTokenRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Validation;

final class RecoveryDatabaseTest extends TestCase
{
    private const string EMAIL = 'recovery-fixture@example.test';
    private const string OLD_PASSWORD = 'Synthetic-Old-Password-2851';
    private const string NEW_PASSWORD = 'Synthetic-Fixture-Password-5831';

    private DatabaseFixture $database;
    private EntityManager $manager;
    private RecoveryDeliveryCipher $cipher;
    private RecoveryOutboxStore $outbox;
    private SymfonyCastsRecoveryTokenStore $tokens;

    protected function setUp(): void
    {
        $this->database = new DatabaseFixture([RecoveryOutboxSchema::TABLE, 'fixture_recovery_token', 'fixture_recovery_account']);
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/Fixtures'], true);
        if (method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $this->manager = new EntityManager($this->database->connection, $configuration);
        (new SchemaTool($this->manager))->createSchema([
            $this->manager->getClassMetadata(RecoveryAccount::class),
            $this->manager->getClassMetadata(RecoveryToken::class),
        ]);
        (new RecoveryOutboxSchema($this->database->connection))->install();
        $this->manager->persist(new RecoveryAccount(1, self::EMAIL, password_hash(self::OLD_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])));
        $this->manager->flush();
        $this->manager->clear();
        $repository = $this->manager->getRepository(RecoveryToken::class);
        self::assertInstanceOf(RecoveryTokenRepository::class, $repository);
        $this->tokens = new SymfonyCastsRecoveryTokenStore($repository, str_repeat('fixture-secret-', 4), 3600, 300);
        $this->cipher = new RecoveryDeliveryCipher(base64_encode(str_repeat('k', 32)), 'fixture');
        $this->outbox = new RecoveryOutboxStore($this->database->connection, $this->cipher, 'fixture');
    }

    protected function tearDown(): void
    {
        $this->manager->close();
        $this->database->close();
    }

    public function testActualTokenIssuanceDeliveryAndSingleUseRedemption(): void
    {
        $service = $this->service();
        $request = new RecoveryRequest(self::EMAIL);
        $delivery = $service->issueRequest($request);
        self::assertNotNull($delivery);
        $token = $delivery->token->getToken();
        $this->manager->clear();

        self::assertSame(1, $this->tokenCount());
        self::assertNull($service->issueRequest($request));
        self::assertSame(1, $this->tokenCount());
        $claim = $this->outbox->claim(time());
        self::assertNotNull($claim);
        self::assertSame($request->id, $claim->requestId);
        $payload = $this->cipher->open($claim->requestId, $claim->sealed);
        self::assertNotNull($payload);
        self::assertSame($token, $service->prepareDelivery($payload)?->token->getToken());
        self::assertTrue($this->outbox->complete($claim));

        self::assertFalse($service->complete($token, 'short'));
        self::assertSame(1, $this->tokenCount());
        self::assertTrue($service->complete($token, self::NEW_PASSWORD));
        $this->manager->clear();
        self::assertSame(0, $this->tokenCount());
        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->passwordHash()));
        self::assertFalse($service->complete($token, self::OLD_PASSWORD));
        self::assertNull($service->prepareDelivery($payload));
    }

    public function testActualDatabaseConstraintFailureRollsBackTokenAndOutbox(): void
    {
        $writer = $this->createStub(RecoveryOutboxWriterInterface::class);
        $writer->method('connection')->willReturn($this->database->connection);
        $writer->method('hasReceipt')->willReturn(false);
        $writer->method('record')->willReturnCallback(function (string $id, ?RecoveryDelivery $delivery, int $until, int $now): void {
            self::assertSame(1, $this->tokenCount());
            $this->outbox->record($id, $delivery, $until, $now);
            // The second INSERT violates the actual composite primary key.
            $this->outbox->record($id, $delivery, $until, $now);
        });

        try {
            $this->service($writer)->issue(self::EMAIL);
            self::fail('The database must reject the duplicate outbox receipt.');
        } catch (UniqueConstraintViolationException) {
            self::assertFalse($this->database->connection->isTransactionActive());
            self::assertSame(0, $this->tokenCount());
            self::assertSame(0, (int) $this->database->connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE));
            self::assertTrue(password_verify(self::OLD_PASSWORD, $this->passwordHash()));
        }
    }

    public function testFailureAfterActualCredentialFlushRestoresTokenAndPassword(): void
    {
        $service = $this->service();
        $delivery = $service->issue(self::EMAIL);
        self::assertNotNull($delivery);
        $token = $delivery->token->getToken();
        $before = $this->passwordHash();

        try {
            $this->service(failAfterSave: true)->complete($token, self::NEW_PASSWORD);
            self::fail('The synthetic failure after flush must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Synthetic failure after credential flush.', $exception->getMessage());
            self::assertFalse($this->database->connection->isTransactionActive());
            self::assertSame(1, $this->tokenCount());
            self::assertSame($before, $this->passwordHash());
        }
    }

    private function service(?RecoveryOutboxWriterInterface $writer = null, bool $failAfterSave = false): RecoveryService
    {
        // A host fixture backed by the real ORM, not a simulated token store.
        // Sequential scenarios here; lock contention is a separate test phase.
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('connection')->willReturn($this->database->connection);
        $accounts->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->manager->wrapInTransaction(static fn (): mixed => $operation()));
        $accounts->method('findRecipient')->willReturnCallback(function (string $identifier): ?RecoveryRecipient {
            $account = $this->manager->find(RecoveryAccount::class, 1);

            return $account instanceof RecoveryAccount && $identifier === $account->email ? new RecoveryRecipient($account, $account->email) : null;
        });
        $accounts->method('canRecover')->willReturnCallback(static fn (UserInterface $user): bool => $user instanceof RecoveryAccount);
        $accounts->method('verifiedRecoveryAddress')->willReturnCallback(static fn (UserInterface $user): ?string => $user instanceof RecoveryAccount ? $user->email : null);
        $accounts->method('savePassword')->willReturnCallback(function (UserInterface $user, string $password) use ($failAfterSave): void {
            self::assertInstanceOf(RecoveryAccount::class, $user);
            $user->passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
            $this->manager->flush();
            if ($failAfterSave) {
                self::assertSame(0, $this->tokenCount());
                self::assertTrue(password_verify($password, $this->passwordHash()));

                throw new \RuntimeException('Synthetic failure after credential flush.');
            }
        });

        return new RecoveryService(
            new RecoveryPersistence($accounts, $this->tokens, new PasswordPolicy(), Validation::createValidator(), $writer ?? $this->outbox),
            new PasswordActivityRecorder(null, null, null),
        );
    }

    private function tokenCount(): int
    {
        return (int) $this->database->connection->fetchOne('SELECT COUNT(*) FROM fixture_recovery_token');
    }

    private function passwordHash(): string
    {
        return (string) $this->database->connection->fetchOne('SELECT password_hash FROM fixture_recovery_account WHERE id = 1');
    }
}
