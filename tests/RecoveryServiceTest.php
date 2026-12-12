<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Novora\UserCenterBundle\Recovery\RecoveryAccountHandlerInterface;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxWriterInterface;
use Novora\UserCenterBundle\Recovery\RecoveryPersistence;
use Novora\UserCenterBundle\Recovery\RecoveryRecipient;
use Novora\UserCenterBundle\Recovery\RecoveryRequest;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use Novora\UserCenterBundle\Recovery\RecoveryTokenStoreInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Validator\Constraints\NotCompromisedPasswordValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ExpiredResetPasswordTokenException;
use SymfonyCasts\Bundle\ResetPassword\Exception\InvalidResetPasswordTokenException;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;

final class RecoveryServiceTest extends TestCase
{
    private const string TOKEN = 'abcdefghijklmnopqrstABCDEFGHIJKLMNOPQRST';
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->connection->close();
    }

    public function testIssuanceExpiresWhileWaitingForTheHostLock(): void
    {
        $clock = new MockClock();
        $request = new RecoveryRequest('viewer', requestedAt: $clock->now()->getTimestamp() - RecoveryRequest::MAX_AGE + 1);
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('connection')->willReturn($this->connection);
        $accounts->expects(self::once())->method('transactional')->willReturnCallback(function (\Closure $operation) use ($clock): mixed {
            return $this->connection->transactional(static function () use ($operation, $clock): mixed {
                $clock->sleep(1);

                return $operation();
            });
        });
        $accounts->expects(self::never())->method('findRecipient');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->method('connection')->willReturn($this->connection);
        $tokens->expects(self::never())->method('generateResetToken');
        $outbox = $this->createMock(RecoveryOutboxWriterInterface::class);
        $outbox->method('connection')->willReturn($this->connection);
        $outbox->expects(self::never())->method('hasReceipt');
        $outbox->expects(self::never())->method('record');

        $persistence = new RecoveryPersistence($accounts, $tokens, new PasswordPolicy(), Validation::createValidator(), $outbox, $clock);
        self::assertNull($persistence->issueRequest($request)->delivery);
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testUnknownAccountDoesNotGenerateToken(): void
    {
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->connection->transactional($operation));
        $accounts->expects(self::once())->method('findRecipient')->with('unknown')->willReturn(null);
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::never())->method('generateResetToken');

        self::assertNull($this->service($accounts, $tokens)->issue('unknown'));
    }

    public function testIssueUsesStoredAddressAndEligibility(): void
    {
        $user = new InMemoryUser('viewer', null);
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->connection->transactional($operation));
        $accounts->method('findRecipient')->willReturn(new RecoveryRecipient($user, 'verified@example.test'));
        $accounts->method('canRecover')->willReturn(true);
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $token = new ResetPasswordToken(self::TOKEN, new \DateTimeImmutable('+1 hour'), time());
        $tokens->expects(self::once())->method('generateResetToken')->with($user)->willReturn($token);

        $delivery = $this->service($accounts, $tokens)->issue('input@example.test');
        self::assertNotNull($delivery);
        self::assertSame('verified@example.test', $delivery->recipient->email);
        self::assertSame($token, $delivery->token);
    }

    public function testInvalidAndExpiredTokensDoNotWrite(): void
    {
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->connection->transactional($operation));
        $accounts->expects(self::never())->method('savePassword');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::once())->method('validateTokenAndFetchUser')->with(self::TOKEN)->willThrowException(new ExpiredResetPasswordTokenException());
        $tokens->expects(self::never())->method('removeResetRequest');
        $service = $this->service($accounts, $tokens);

        self::assertFalse($service->complete('malformed', 'Synthetic-Fixture-Password-5831'));
        self::assertFalse($service->complete(self::TOKEN, 'Synthetic-Fixture-Password-5831'));
    }

    public function testWeakPasswordDoesNotConsumeValidToken(): void
    {
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(fn (\Closure $operation): mixed => $this->connection->transactional($operation));
        $accounts->method('canRecover')->willReturn(true);
        $accounts->expects(self::never())->method('savePassword');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->method('validateTokenAndFetchUser')->willReturn(new InMemoryUser('viewer', null));
        $tokens->expects(self::never())->method('removeResetRequest');

        self::assertFalse($this->service($accounts, $tokens)->complete(self::TOKEN, 'short'));
    }

    public function testCompletionRevalidatesAndConsumesWithinTransaction(): void
    {
        $user = new InMemoryUser('viewer', null);
        $password = 'Synthetic-Fixture-Password-5831';
        $inside = false;
        $consumed = false;
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(function (\Closure $operation) use (&$inside): mixed {
            $inside = true;
            try {
                return $this->connection->transactional($operation);
            } finally {
                $inside = false;
            }
        });
        $accounts->method('canRecover')->willReturn(true);
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::exactly(2))->method('validateTokenAndFetchUser')->willReturnCallback(static function () use (&$inside, &$consumed, $user): InMemoryUser {
            self::assertTrue($inside);
            if ($consumed) {
                throw new InvalidResetPasswordTokenException();
            }

            return $user;
        });
        $tokens->expects(self::once())->method('removeResetRequest')->with(self::TOKEN)->willReturnCallback(static function () use (&$inside, &$consumed): void {
            self::assertTrue($inside);
            $consumed = true;
        });
        $accounts->expects(self::once())->method('savePassword')->with($user, $password)->willReturnCallback(static function () use (&$inside, &$consumed): void {
            self::assertTrue($inside);
            self::assertTrue($consumed);
        });
        $service = $this->service($accounts, $tokens);

        self::assertTrue($service->complete(self::TOKEN, $password));
        self::assertFalse($service->complete(self::TOKEN, $password));
    }

    public function testUnavailableBreachServiceCannotStartAWriteOrConsumeTheToken(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 503]));
        $validator = Validation::createValidatorBuilder()->setConstraintValidatorFactory(new ConstraintValidatorFactory([
            NotCompromisedPasswordValidator::class => new NotCompromisedPasswordValidator($client),
        ]))->getValidator();
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('connection')->willReturn($this->connection);
        $accounts->method('canRecover')->willReturn(true);
        $accounts->expects(self::never())->method('transactional');
        $accounts->expects(self::never())->method('savePassword');
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->method('connection')->willReturn($this->connection);
        $tokens->method('validateTokenAndFetchUser')->willReturn(new InMemoryUser('viewer', null));
        $tokens->expects(self::never())->method('removeResetRequest');
        $outbox = $this->createStub(RecoveryOutboxWriterInterface::class);
        $outbox->method('connection')->willReturn($this->connection);
        $persistence = new RecoveryPersistence($accounts, $tokens, new PasswordPolicy(checkCompromised: true), $validator, $outbox);
        $service = new RecoveryService($persistence, new PasswordActivityRecorder(null, null, null));
        $this->expectException(ServerExceptionInterface::class);

        $service->complete(self::TOKEN, 'Synthetic-Fixture-Password-5831');
    }

    public function testTwoActiveTransactionsOnDifferentConnectionsAreRejected(): void
    {
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->beginTransaction();
        $other->beginTransaction();
        try {
            $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
            $accounts->method('connection')->willReturn($this->connection);
            $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
            $tokens->method('connection')->willReturn($other);
            $tokens->expects(self::never())->method('generateResetToken');
            $outbox = $this->createStub(RecoveryOutboxWriterInterface::class);
            $outbox->method('connection')->willReturn($this->connection);
            $this->expectException(\LogicException::class);

            new RecoveryPersistence($accounts, $tokens, new PasswordPolicy(), Validation::createValidator(), $outbox);
        } finally {
            $other->rollBack();
            $other->close();
            $this->connection->rollBack();
        }
    }

    public function testMissingHostTransactionCannotIssueToken(): void
    {
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(static fn (\Closure $operation): mixed => $operation());
        $tokens = $this->createMock(RecoveryTokenStoreInterface::class);
        $tokens->expects(self::never())->method('generateResetToken');
        $this->expectException(\LogicException::class);

        $this->service($accounts, $tokens)->issue('viewer');
    }

    private function service(RecoveryAccountHandlerInterface $accounts, RecoveryTokenStoreInterface $tokens): RecoveryService
    {
        $accounts->method('connection')->willReturn($this->connection);
        $tokens->method('connection')->willReturn($this->connection);
        $outbox = $this->createStub(RecoveryOutboxWriterInterface::class);
        $outbox->method('connection')->willReturn($this->connection);

        return new RecoveryService(new RecoveryPersistence($accounts, $tokens, new PasswordPolicy(), Validation::createValidator(), $outbox), new PasswordActivityRecorder(null, null, null));
    }
}
