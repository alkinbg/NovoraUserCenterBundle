<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityRepository;
use Novora\UserCenterBundle\Recovery\RecoveryTokenRepositoryInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordRequestInterface;
use SymfonyCasts\Bundle\ResetPassword\Persistence\Repository\ResetPasswordRequestRepositoryTrait;

/** @extends EntityRepository<RecoveryToken> */
final class RecoveryTokenRepository extends EntityRepository implements RecoveryTokenRepositoryInterface
{
    use ResetPasswordRequestRepositoryTrait;

    public function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    public function createResetPasswordRequest(object $user, \DateTimeInterface $expiresAt, string $selector, #[\SensitiveParameter] string $hashedToken): ResetPasswordRequestInterface
    {
        if (!$user instanceof RecoveryAccount) {
            throw new \InvalidArgumentException('Unexpected fixture account.');
        }

        return new RecoveryToken($user, $expiresAt, $selector, $hashedToken);
    }
}
