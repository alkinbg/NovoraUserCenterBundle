<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Novora\UserCenterBundle\Recovery\RecoveryAccountHandlerInterface;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxWriterInterface;
use Novora\UserCenterBundle\Recovery\RecoveryRecipient;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Validator\Validation;
use SymfonyCasts\Bundle\ResetPassword\Exception\ExpiredResetPasswordTokenException;
use SymfonyCasts\Bundle\ResetPassword\Exception\InvalidResetPasswordTokenException;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

final class RecoveryServiceTest extends TestCase
{
    private const string TOKEN = 'abcdefghijklmnopqrstABCDEFGHIJKLMNOPQRST';

    public function testUnknownAccountDoesNotGenerateToken(): void
    {
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(static fn (\Closure $operation): mixed => $operation());
        $accounts->expects(self::once())->method('findRecipient')->with('unknown')->willReturn(null);
        $tokens = $this->createMock(ResetPasswordHelperInterface::class);
        $tokens->expects(self::never())->method('generateResetToken');

        self::assertNull($this->service($accounts, $tokens)->issue('unknown'));
    }

    public function testIssueUsesStoredAddressAndEligibility(): void
    {
        $user = new InMemoryUser('viewer', null);
        $accounts = $this->createStub(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(static fn (\Closure $operation): mixed => $operation());
        $accounts->method('findRecipient')->willReturn(new RecoveryRecipient($user, 'verified@example.test'));
        $accounts->method('canRecover')->willReturn(true);
        $tokens = $this->createMock(ResetPasswordHelperInterface::class);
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
        $accounts->method('transactional')->willReturnCallback(static fn (\Closure $operation): mixed => $operation());
        $accounts->expects(self::never())->method('savePassword');
        $tokens = $this->createMock(ResetPasswordHelperInterface::class);
        $tokens->expects(self::once())->method('validateTokenAndFetchUser')->with(self::TOKEN)->willThrowException(new ExpiredResetPasswordTokenException());
        $tokens->expects(self::never())->method('removeResetRequest');
        $service = $this->service($accounts, $tokens);

        self::assertFalse($service->complete('malformed', 'Synthetic-Fixture-Password-5831'));
        self::assertFalse($service->complete(self::TOKEN, 'Synthetic-Fixture-Password-5831'));
    }

    public function testWeakPasswordDoesNotConsumeValidToken(): void
    {
        $accounts = $this->createMock(RecoveryAccountHandlerInterface::class);
        $accounts->method('transactional')->willReturnCallback(static fn (\Closure $operation): mixed => $operation());
        $accounts->method('canRecover')->willReturn(true);
        $accounts->expects(self::never())->method('savePassword');
        $tokens = $this->createMock(ResetPasswordHelperInterface::class);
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
        $accounts->method('transactional')->willReturnCallback(static function (\Closure $operation) use (&$inside): mixed {
            $inside = true;
            try {
                return $operation();
            } finally {
                $inside = false;
            }
        });
        $accounts->method('canRecover')->willReturn(true);
        $tokens = $this->createMock(ResetPasswordHelperInterface::class);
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

    private function service(RecoveryAccountHandlerInterface $accounts, ResetPasswordHelperInterface $tokens): RecoveryService
    {
        return new RecoveryService($accounts, $tokens, new PasswordPolicy(), Validation::createValidator(), new PasswordActivityRecorder(null, null, null), $this->createStub(RecoveryOutboxWriterInterface::class));
    }
}
