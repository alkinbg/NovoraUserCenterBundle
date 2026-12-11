<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\User\UserInterface;
use SymfonyCasts\Bundle\ResetPassword\Generator\ResetPasswordRandomGenerator;
use SymfonyCasts\Bundle\ResetPassword\Generator\ResetPasswordTokenGenerator;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelper;
use SymfonyCasts\Bundle\ResetPassword\Util\ResetPasswordCleaner;

/**
 * @internal Isolate upstream helper construction here. The exact repository
 * whose connection is verified is the repository used by the helper.
 */
final readonly class SymfonyCastsRecoveryTokenStore implements RecoveryTokenStoreInterface
{
    private ResetPasswordHelper $helper;

    public function __construct(
        private RecoveryTokenRepositoryInterface $repository,
        #[\SensitiveParameter] string $secret,
        int $lifetime,
        int $throttle,
    ) {
        if ('' === $secret || $lifetime < 1 || $throttle < 1 || $throttle > $lifetime) {
            throw new \InvalidArgumentException('Invalid recovery token settings.');
        }
        // Scheduled cleanup is separate from issuance and validation. In
        // particular a read-only token validation must not delete other rows.
        $this->helper = new ResetPasswordHelper(
            new ResetPasswordTokenGenerator($secret, new ResetPasswordRandomGenerator()),
            new ResetPasswordCleaner($repository, false),
            $repository,
            $lifetime,
            $throttle,
        );
    }

    public function connection(): Connection
    {
        return $this->repository->connection();
    }

    public function generateResetToken(UserInterface $user): ResetPasswordToken
    {
        return $this->helper->generateResetToken($user);
    }

    public function validateTokenAndFetchUser(#[\SensitiveParameter] string $token): object
    {
        return $this->helper->validateTokenAndFetchUser($token);
    }

    public function removeResetRequest(#[\SensitiveParameter] string $token): void
    {
        $this->helper->removeResetRequest($token);
    }
}
