<?php

declare(strict_types=1);

namespace Novora\Demo\Recovery;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Novora\Demo\Entity\DemoAccount;
use Novora\UserCenterBundle\Recovery\RecoveryAccountHandlerInterface;
use Novora\UserCenterBundle\Recovery\RecoveryRecipient;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Synthetic SQLite example; real hosts define their own verified recovery addresses. */
final readonly class DemoRecoveryAccountHandler implements RecoveryAccountHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $manager,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    public function connection(): Connection
    {
        return $this->manager->getConnection();
    }

    public function findRecipient(#[\SensitiveParameter] string $identifier): ?RecoveryRecipient
    {
        $email = strtolower(trim($identifier));
        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $user = $this->manager->getRepository(DemoAccount::class)->findOneBy(['email' => $email]);
        if (!$user instanceof DemoAccount || !$this->canRecover($user)) {
            return null;
        }

        // The local-only synthetic addresses are treated as verified fixtures.
        return new RecoveryRecipient($user, $user->getUserIdentifier());
    }

    public function verifiedRecoveryAddress(UserInterface $user): ?string
    {
        return $this->canRecover($user) ? $user->getUserIdentifier() : null;
    }

    public function canRecover(UserInterface $user): bool
    {
        if (!$user instanceof DemoAccount) {
            return false;
        }
        $this->manager->refresh($user);

        return $user->isEnabled()
            && null !== $user->getPassword()
            && [] === array_diff($user->getRoles(), ['ROLE_USER', 'ROLE_DEMO_REPORTS'])
            && str_ends_with($user->getUserIdentifier(), '@example.test');
    }

    public function transactional(\Closure $operation): mixed
    {
        return $this->manager->wrapInTransaction(function () use ($operation): mixed {
            // Share the lifecycle serialization point. SQLite's write lock
            // prevents another credential write between validation and commit.
            if (1 !== $this->manager->getConnection()->executeStatement('UPDATE demo_lifecycle_guard SET next_id = next_id WHERE id = 1')) {
                throw new \LogicException('The demo recovery guard is missing.');
            }

            return $operation();
        });
    }

    public function savePassword(UserInterface $user, #[\SensitiveParameter] string $password): void
    {
        if (!$user instanceof DemoAccount || !$this->manager->getConnection()->isTransactionActive()) {
            throw new \LogicException('A demo recovery write requires an active transaction.');
        }
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
        $this->manager->flush();
    }
}
