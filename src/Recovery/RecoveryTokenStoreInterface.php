<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\User\UserInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;

/** @internal Token operations bound to the verified persistence connection. */
interface RecoveryTokenStoreInterface
{
    public function connection(): Connection;

    public function generateResetToken(UserInterface $user): ResetPasswordToken;

    public function validateTokenAndFetchUser(#[\SensitiveParameter] string $token): object;

    public function removeResetRequest(#[\SensitiveParameter] string $token): void;
}
