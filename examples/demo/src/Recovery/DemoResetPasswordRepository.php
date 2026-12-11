<?php

declare(strict_types=1);

namespace Novora\Demo\Recovery;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Novora\Demo\Entity\DemoAccount;
use Novora\Demo\Entity\DemoResetPasswordRequest;
use Novora\UserCenterBundle\Recovery\RecoveryTokenRepositoryInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordRequestInterface;
use SymfonyCasts\Bundle\ResetPassword\Persistence\Repository\ResetPasswordRequestRepositoryTrait;

/** @extends ServiceEntityRepository<DemoResetPasswordRequest> */
final class DemoResetPasswordRepository extends ServiceEntityRepository implements RecoveryTokenRepositoryInterface
{
    use ResetPasswordRequestRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DemoResetPasswordRequest::class);
    }

    public function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    public function createResetPasswordRequest(object $user, \DateTimeInterface $expiresAt, string $selector, #[\SensitiveParameter] string $hashedToken): ResetPasswordRequestInterface
    {
        if (!$user instanceof DemoAccount) {
            throw new \InvalidArgumentException('Unexpected demo account type.');
        }

        return new DemoResetPasswordRequest($user, $expiresAt, $selector, $hashedToken);
    }

    public function getUserIdentifier(object $user): string
    {
        if (!$user instanceof DemoAccount) {
            throw new \InvalidArgumentException('Unexpected demo account type.');
        }
        // Bind the upstream HMAC to fresh credential and address state. A link
        // issued before a password or recovery-address change becomes invalid.
        $this->getEntityManager()->refresh($user);

        return $user->getId().':'.hash('sha256', ($user->getPassword() ?? '')."\0".$user->getUserIdentifier());
    }
}
