<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Novora\UserCenterBundle\Recovery\RecoveryAccountHandlerInterface;
use Novora\UserCenterBundle\Recovery\RecoveryRecipient;
use Symfony\Component\Security\Core\User\UserInterface;

/** Synthetic single-account host adapter; all credential writes share this row lock. */
final readonly class ConcurrentRecoveryAccounts implements RecoveryAccountHandlerInterface
{
    public const string EMAIL = 'concurrent@example.test';

    public function __construct(private EntityManager $manager)
    {
    }

    public function connection(): Connection
    {
        return $this->manager->getConnection();
    }

    public function transactional(\Closure $operation): mixed
    {
        return $this->manager->wrapInTransaction(function () use ($operation): mixed {
            if (1 !== (int) $this->connection()->fetchOne('SELECT id FROM fixture_recovery_account WHERE id = 1 FOR UPDATE')) {
                throw new \LogicException('The fixture account lock is missing.');
            }
            // Do not trust an entity that was loaded before acquiring the lock.
            $this->manager->clear();

            return $operation();
        });
    }

    public function findRecipient(#[\SensitiveParameter] string $identifier): ?RecoveryRecipient
    {
        $account = $this->manager->find(RecoveryAccount::class, 1);

        return $account instanceof RecoveryAccount && $identifier === $account->email ? new RecoveryRecipient($account, $account->email) : null;
    }

    public function canRecover(UserInterface $user): bool
    {
        return $user instanceof RecoveryAccount && 1 === $user->id;
    }

    public function verifiedRecoveryAddress(UserInterface $user): ?string
    {
        return $this->canRecover($user) ? self::EMAIL : null;
    }

    public function savePassword(UserInterface $user, #[\SensitiveParameter] string $password): void
    {
        if (!$user instanceof RecoveryAccount || !$this->connection()->isTransactionActive()) {
            throw new \LogicException('A locked fixture account is required.');
        }
        $user->passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $this->manager->flush();
    }

    public static function password(int $worker): string
    {
        return 'Synthetic-Parallel-Password-5831-'.$worker;
    }
}
