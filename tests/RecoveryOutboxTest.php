<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Novora\UserCenterBundle\Maintenance\RetentionBatch;
use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Novora\UserCenterBundle\Recovery\RecoveryAccountHandlerInterface;
use Novora\UserCenterBundle\Recovery\RecoveryDelivery;
use Novora\UserCenterBundle\Recovery\RecoveryDeliveryCipher;
use Novora\UserCenterBundle\Recovery\RecoveryDeliveryWorker;
use Novora\UserCenterBundle\Recovery\RecoveryMailer;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxSchema;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxStore;
use Novora\UserCenterBundle\Recovery\RecoveryPersistence;
use Novora\UserCenterBundle\Recovery\RecoveryRecipient;
use Novora\UserCenterBundle\Recovery\RecoveryRequest;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use Novora\UserCenterBundle\Recovery\RecoverySettings;
use Novora\UserCenterBundle\Recovery\RecoveryTokenStoreInterface;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseQueryCounter;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\InvalidResetPasswordTokenException;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class RecoveryOutboxTest extends TestCase
{
    private const string TOKEN = 'abcdefghijklmnopqrstABCDEFGHIJKLMNOPQRST';
    private const string REQUEST = '0123456789abcdef0123456789abcdef';
    private DatabaseFixture $database;
    private Connection $connection;
    private RecoveryDeliveryCipher $cipher;
    private RecoveryOutboxStore $outbox;
    private int $now;
    private DatabaseQueryCounter $counter;

    protected function setUp(): void
    {
        $this->now = time();
        $this->counter = new DatabaseQueryCounter();
        $config = new Configuration();
        $config->setMiddlewares([new Middleware($this->counter)]);
        $this->database = new DatabaseFixture([RecoveryOutboxSchema::TABLE, 'fixture_tokens'], $config);
        $this->connection = $this->database->connection;
        (new RecoveryOutboxSchema($this->connection))->install();
        $this->cipher = new RecoveryDeliveryCipher(base64_encode(str_repeat('k', 32)), 'fixture');
        $this->outbox = new RecoveryOutboxStore($this->connection, $this->cipher, 'fixture');
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->database->close();
    }

    public function testAuthenticatedEncryptionBindsSourceAndRequest(): void
    {
        $sealed = $this->cipher->seal(self::REQUEST, $this->delivery());
        self::assertStringNotContainsString(self::TOKEN, $sealed);
        self::assertStringNotContainsString('verified@example.test', $sealed);
        self::assertSame(self::TOKEN, $this->cipher->open(self::REQUEST, $sealed)?->token);
        self::assertSame('verified@example.test', $this->cipher->open(self::REQUEST, $sealed)?->email);
        self::assertNotSame($sealed, $this->cipher->seal(self::REQUEST, $this->delivery()));
        self::assertNull($this->cipher->open(str_repeat('a', 32), $sealed));
        self::assertNull((new RecoveryDeliveryCipher(base64_encode(str_repeat('k', 32)), 'other'))->open(self::REQUEST, $sealed));
        self::assertNull((new RecoveryDeliveryCipher(base64_encode(str_repeat('x', 32)), 'fixture'))->open(self::REQUEST, $sealed));
        $bytes = base64_decode($sealed, true);
        self::assertIsString($bytes);
        $bytes[30] = chr(ord($bytes[30]) ^ 1);
        self::assertNull($this->cipher->open(self::REQUEST, base64_encode($bytes)));
    }

    public function testIssuanceCannotUseAnIndependentConnection(): void
    {
        $this->expectException(\LogicException::class);
        $this->outbox->record(self::REQUEST, $this->delivery(), $this->now + 3600, $this->now);
    }

    public function testTokenAndOutboxRollbackTogether(): void
    {
        $this->connection->executeStatement('CREATE TABLE fixture_tokens (id INTEGER PRIMARY KEY)');
        $this->connection->beginTransaction();
        $this->connection->insert('fixture_tokens', ['id' => 1]);
        $this->outbox->record(self::REQUEST, $this->delivery(), $this->now + 3600, $this->now);
        self::assertTrue($this->outbox->hasReceipt(self::REQUEST));
        $this->connection->rollBack();
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM fixture_tokens'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE));
        self::assertNull($this->outbox->claim($this->now));
    }

    public function testSeparateConnectionsSeeOnlyCommittedEntriesAndRejectStaleLeases(): void
    {
        $path = null;
        if ('sqlite' === $this->database->engine) {
            $path = tempnam(sys_get_temp_dir(), 'novora-outbox-');
            self::assertIsString($path);
            $first = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
            $second = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        } else {
            $first = $this->connection;
            $second = $this->database->peer();
        }

        try {
            (new RecoveryOutboxSchema($first))->install();
            $one = new RecoveryOutboxStore($first, $this->cipher, 'fixture');
            $two = new RecoveryOutboxStore($second, $this->cipher, 'fixture');
            $first->beginTransaction();
            $one->record(self::REQUEST, $this->delivery(), $this->now + 3600, $this->now);
            self::assertNull($two->claim($this->now));
            $first->commit();

            $claim = $two->claim($this->now);
            self::assertNotNull($claim);
            self::assertNull($one->claim($this->now));
            $reclaimed = $one->claim($this->now + RecoveryOutboxStore::LEASE_SECONDS);
            self::assertNotNull($reclaimed);
            self::assertSame($claim->sealed, $reclaimed->sealed);
            self::assertSame(2, $reclaimed->attempts);
            self::assertFalse($two->complete($claim));
            self::assertTrue($one->complete($reclaimed));
            self::assertNull($two->claim($this->now + RecoveryOutboxStore::LEASE_SECONDS));
            $first->beginTransaction();
            self::assertTrue($one->hasReceipt(self::REQUEST));
            $first->commit();
        } finally {
            if ($first->isTransactionActive()) {
                $first->rollBack();
            }
            $second->close();
            if (null !== $path) {
                $first->close();
                unlink($path);
            }
        }
    }

    public function testDeliveryCleanupIsBoundedAndScheduledPurgeKeepsLiveReceipts(): void
    {
        $this->connection->transactional(function (): void {
            for ($i = 1; $i <= 5; ++$i) {
                $this->outbox->record(sprintf('%032x', $i), $this->delivery(), $this->now + 3600, $this->now);
            }
            $this->outbox->record(self::REQUEST, $this->delivery(), $this->now + 7200, $this->now);
        });
        $expired = $this->now + 3600;
        self::assertSame(2, $this->outbox->purge($expired, new RetentionBatch(2, singlePass: true)));
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE.' WHERE payload IS NOT NULL'));
        self::assertSame(3, $this->outbox->purge($expired, new RetentionBatch(2)));
        self::assertSame([self::REQUEST], $this->connection->fetchFirstColumn('SELECT request_id FROM '.RecoveryOutboxSchema::TABLE.' WHERE payload IS NULL'));
        self::assertSame(0, $this->outbox->purge($expired));
        self::assertSame(1, $this->outbox->purge($this->now + 7200));
    }

    public function testWorkerContinuesAfterThreeLostLeasesAndStopsWhenEmpty(): void
    {
        $worker = $this->contendedWorker(4, 3);
        self::assertTrue($worker->process($this->now));
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE.' WHERE lease_token IS NOT NULL AND attempts = 1'));
        $this->counter->reset();
        self::assertNull($worker->process($this->now));
        self::assertSame(1, $this->counter->queries);
    }

    public function testPersistentContentionYieldsWithoutConsumingTheNextEntry(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('contention'));
        $worker = $this->contendedWorker(10, 9, $logger);
        self::assertNull($worker->process($this->now));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE.' WHERE attempts = 0'));
        self::assertTrue($worker->process($this->now));
    }

    private function contendedWorker(int $rows, int $losses, ?LoggerInterface $logger = null): RecoveryDeliveryWorker
    {
        $this->connection->transactional(function () use ($rows): void {
            for ($i = 1; $i <= $rows; ++$i) {
                $this->outbox->record(sprintf('%032x', $i), $this->delivery(), $this->now + 3600, $this->now);
            }
        });
        $peer = 'sqlite' === $this->database->engine ? $this->connection : $this->database->peer();
        $other = new RecoveryOutboxStore($peer, $this->cipher, 'fixture');
        $this->counter->reset();
        $this->interceptLeases($other, $losses);

        // A revoked token is handled without sending mail.
        $tokens = $this->createStub(RecoveryTokenStoreInterface::class);
        $tokens->method('validateTokenAndFetchUser')->willThrowException(new InvalidResetPasswordTokenException());
        $mail = $this->createMock(TransportInterface::class);
        $mail->expects(self::never())->method('send');

        return new RecoveryDeliveryWorker($this->outbox, $this->cipher, $this->service($this->createStub(RecoveryAccountHandlerInterface::class), $tokens), $this->mailer($mail), $logger);
    }

    private function interceptLeases(RecoveryOutboxStore $other, int $remaining): void
    {
        $this->counter->beforeLease = function () use ($other, $remaining): void {
            self::assertNotNull($other->claim($this->now));
            if ($remaining > 1) {
                $this->interceptLeases($other, $remaining - 1);
            }
        };
    }

    public function testRetryIsBoundedAndExpiryClearsCiphertext(): void
    {
        $this->record();
        $now = $this->now;
        for ($i = 1; $i <= RecoveryOutboxStore::MAX_ATTEMPTS; ++$i) {
            $claim = $this->outbox->claim($now);
            self::assertNotNull($claim);
            self::assertSame($i, $claim->attempts);
            self::assertTrue($this->outbox->retry($claim, $now));
            self::assertNull($this->outbox->claim($now));
            $now += 300;
        }
        self::assertNull($this->outbox->claim($now));
        self::assertNull($this->connection->fetchOne('SELECT payload FROM '.RecoveryOutboxSchema::TABLE));
        self::assertSame(1, $this->outbox->purge($this->now + 3600));

        $this->record();
        self::assertNull($this->outbox->claim($this->now + 3600));
        self::assertSame(1, $this->outbox->purge($this->now + 3600));
    }

    public function testSeparateDeliveryAttemptsReuseTheSameCommittedToken(): void
    {
        $user = new InMemoryUser('viewer', null);
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->connection->transactional($operation));
        $accounts->method('findRecipient')->willReturn(new RecoveryRecipient($user, 'verified@example.test'));
        $accounts->method('canRecover')->willReturn(true);
        $accounts->method('verifiedRecoveryAddress')->willReturn('verified@example.test');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::once())->method('generateResetToken')->with($user)->willReturn($this->delivery()->token);
        $tokens->expects(self::exactly(2))->method('validateTokenAndFetchUser')->with(self::TOKEN)->willReturn($user);
        $service = $this->service($accounts, $tokens);
        // Deliberately separate the request timestamp from committed availability.
        $request = new RecoveryRequest('viewer', self::REQUEST, $this->now - 60);
        self::assertNotNull($service->issueRequest($request));
        self::assertNull($service->issueRequest($request));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE));

        $attempts = 0;
        $mail = $this->createMock(TransportInterface::class);
        $mail->expects(self::exactly(2))->method('send')->willReturnCallback(static function (Email $email) use (&$attempts): SentMessage {
            self::assertSame('verified@example.test', $email->getTo()[0]->getAddress());
            self::assertSame('https://accounts.example.test/reset-password/verify?token='.self::TOKEN, $email->getTextBody());
            if (1 === ++$attempts) {
                throw new \RuntimeException('Synthetic transient failure.');
            }

            return new SentMessage($email, Envelope::create($email));
        });
        $first = new RecoveryDeliveryWorker($this->outbox, $this->cipher, $service, $this->mailer($mail), null);
        $available = (int) $this->connection->fetchOne('SELECT available_at FROM '.RecoveryOutboxSchema::TABLE);
        self::assertGreaterThan($request->requestedAt, $available);
        self::assertNull($first->process($request->requestedAt));
        self::assertFalse($first->process($available));
        $retryAt = (int) $this->connection->fetchOne('SELECT available_at FROM '.RecoveryOutboxSchema::TABLE);
        self::assertGreaterThanOrEqual($available + 5, $retryAt);
        self::assertNull($first->process($retryAt - 1));
        // Fresh worker instance reads the same persisted ciphertext.
        $second = new RecoveryDeliveryWorker($this->outbox, $this->cipher, $service, $this->mailer($mail), null);
        self::assertTrue($second->process($retryAt));
        self::assertNull($this->connection->fetchOne('SELECT payload FROM '.RecoveryOutboxSchema::TABLE));
        self::assertNull($service->issueRequest($request));
        self::assertNull($service->issueRequest(new RecoveryRequest('viewer', str_repeat('b', 32), $this->now - 3601)));
    }

    public function testTransportWithoutAcceptanceKeepsEncryptedEntryForRetry(): void
    {
        $this->record();
        $before = $this->connection->fetchOne('SELECT payload FROM '.RecoveryOutboxSchema::TABLE);
        $user = new InMemoryUser('viewer', null);
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('canRecover')->willReturn(true);
        $accounts->method('verifiedRecoveryAddress')->willReturn('verified@example.test');
        $tokens = $this->createStub(RecoveryTokenStoreInterface::class);
        $tokens->method('validateTokenAndFetchUser')->willReturn($user);
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('send')->willReturn(null);
        $worker = new RecoveryDeliveryWorker($this->outbox, $this->cipher, $this->service($accounts, $tokens), $this->mailer($transport), null);

        self::assertFalse($worker->process($this->now));
        self::assertIsString($before);
        self::assertSame($before, $this->connection->fetchOne('SELECT payload FROM '.RecoveryOutboxSchema::TABLE));
        self::assertNull($this->outbox->claim($this->now));
    }

    public function testWorkerCannotReportCompletionOfReclaimedLease(): void
    {
        $this->record();
        $user = new InMemoryUser('viewer', null);
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('canRecover')->willReturn(true);
        $accounts->method('verifiedRecoveryAddress')->willReturn('verified@example.test');
        $tokens = $this->createStub(RecoveryTokenStoreInterface::class);
        $tokens->method('validateTokenAndFetchUser')->willReturn($user);
        $transport = $this->createMock(TransportInterface::class);
        $replacement = null;
        $transport->expects(self::once())->method('send')->willReturnCallback(function (Email $email) use (&$replacement): SentMessage {
            $replacement = $this->outbox->claim($this->now + RecoveryOutboxStore::LEASE_SECONDS);

            return new SentMessage($email, Envelope::create($email));
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Novora recovery delivery lease was lost before acknowledgement.');
        $worker = new RecoveryDeliveryWorker($this->outbox, $this->cipher, $this->service($accounts, $tokens), $this->mailer($transport), $logger);

        self::assertFalse($worker->process($this->now));
        self::assertNotNull($replacement);
        self::assertSame(2, $replacement->attempts);
        self::assertTrue($this->outbox->complete($replacement));
    }

    public function testRealSmtpTemporaryFailureRetriesCommittedLink(): void
    {
        $port = getenv('NOVORA_TEST_SMTP_PORT');
        $capture = getenv('NOVORA_TEST_SMTP_CAPTURE_DIR');
        if (false === $port || false === $capture) {
            self::markTestSkipped('Requires the disposable loopback SMTP fixture.');
        }
        self::assertNotFalse(filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]));
        $user = new InMemoryUser('viewer', null);
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->connection->transactional($operation));
        $accounts->method('findRecipient')->willReturn(new RecoveryRecipient($user, 'verified@example.test'));
        $accounts->method('canRecover')->willReturn(true);
        $accounts->method('verifiedRecoveryAddress')->willReturn('verified@example.test');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::once())->method('generateResetToken')->willReturn($this->delivery()->token);
        $tokens->expects(self::exactly(2))->method('validateTokenAndFetchUser')->with(self::TOKEN)->willReturn($user);
        $service = $this->service($accounts, $tokens);
        self::assertNotNull($service->issueRequest(new RecoveryRequest('viewer', self::REQUEST, $this->now)));

        $dsn = 'smtp://127.0.0.1:'.$port;
        $first = new RecoveryDeliveryWorker($this->outbox, $this->cipher, $service, $this->mailer(Transport::fromDsn($dsn)), null);
        $available = (int) $this->connection->fetchOne('SELECT available_at FROM '.RecoveryOutboxSchema::TABLE);
        self::assertFalse($first->process($available));
        $retryAt = (int) $this->connection->fetchOne('SELECT available_at FROM '.RecoveryOutboxSchema::TABLE);
        self::assertGreaterThanOrEqual($available + 5, $retryAt);
        unset($first);
        $second = new RecoveryDeliveryWorker($this->outbox, $this->cipher, $service, $this->mailer(Transport::fromDsn($dsn)), null);
        self::assertTrue($second->process($retryAt));

        foreach (['attempt-1.eml', 'attempt-2.eml'] as $name) {
            $message = file_get_contents($capture.'/'.$name);
            self::assertIsString($message);
            self::assertStringContainsString('https://accounts.example.test/reset-password/verify?token='.self::TOKEN, quoted_printable_decode($message));
        }
        self::assertFileDoesNotExist($capture.'/attempt-3.eml');
        self::assertNull($this->connection->fetchOne('SELECT payload FROM '.RecoveryOutboxSchema::TABLE));
    }

    public function testCorruptedPayloadIsDiscardedAndReportedWithoutSending(): void
    {
        $this->record();
        $this->connection->executeStatement('UPDATE '.RecoveryOutboxSchema::TABLE.' SET payload = ?', ['corrupt']);
        $mail = $this->createMock(TransportInterface::class);
        $mail->expects(self::never())->method('send');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::never())->method('validateTokenAndFetchUser');
        $worker = new RecoveryDeliveryWorker($this->outbox, $this->cipher, $this->service($this->createStub(RecoveryAccountHandlerInterface::class), $tokens), $this->mailer($mail), null);
        self::assertFalse($worker->process($this->now));
        self::assertNull($this->connection->fetchOne('SELECT payload FROM '.RecoveryOutboxSchema::TABLE));
    }

    public function testRevokedTokenAndChangedAddressAreNeverMailed(): void
    {
        $this->record();
        $user = new InMemoryUser('viewer', null);
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('canRecover')->willReturn(true);
        $accounts->method('verifiedRecoveryAddress')->willReturn('changed@example.test');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::exactly(2))->method('validateTokenAndFetchUser')->willReturnCallback(
            static function () use ($user): InMemoryUser {
                static $attempt = 0;
                if (1 === ++$attempt) {
                    throw new InvalidResetPasswordTokenException();
                }

                return $user;
            },
        );
        $mail = $this->createMock(TransportInterface::class);
        $mail->expects(self::never())->method('send');
        $worker = new RecoveryDeliveryWorker($this->outbox, $this->cipher, $this->service($accounts, $tokens), $this->mailer($mail), null);
        self::assertTrue($worker->process($this->now));
        $this->connection->transactional(function (): void {
            $this->outbox->record(str_repeat('c', 32), $this->delivery(), $this->now + 3600, $this->now);
        });
        self::assertTrue($worker->process($this->now));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE.' WHERE payload IS NOT NULL'));
    }

    private function record(): void
    {
        $this->connection->transactional(function (): void {
            $this->outbox->record(self::REQUEST, $this->delivery(), $this->now + 3600, $this->now);
        });
    }

    private function delivery(): RecoveryDelivery
    {
        return new RecoveryDelivery(
            new RecoveryRecipient(new InMemoryUser('viewer', null), 'verified@example.test'),
            new ResetPasswordToken(self::TOKEN, new \DateTimeImmutable('@'.($this->now + 3600)), $this->now),
        );
    }

    private function service(RecoveryAccountHandlerInterface $accounts, RecoveryTokenStoreInterface $tokens): RecoveryService
    {
        $accounts->method('connection')->willReturn($this->connection);
        $tokens->method('connection')->willReturn($this->connection);

        return new RecoveryService(new RecoveryPersistence($accounts, $tokens, new PasswordPolicy(), Validation::createValidator(), $this->outbox), new PasswordActivityRecorder(null, null, null));
    }

    private function mailer(TransportInterface $mail): RecoveryMailer
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/reset-password/verify?token='.self::TOKEN);
        $twig = new Environment(new ArrayLoader([
            '@NovoraUserCenter/recovery/email.txt.twig' => '{{ reset_url }}',
            '@NovoraUserCenter/recovery/email.html.twig' => '{{ reset_url }}',
        ]));
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Reset your password');

        return new RecoveryMailer(new RecoverySettings('https://accounts.example.test', 'security@example.test', 'app_login'), $mail, $urls, $twig, $translator);
    }
}
