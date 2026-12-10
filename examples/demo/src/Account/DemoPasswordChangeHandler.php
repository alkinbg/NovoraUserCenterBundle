<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Doctrine\ORM\EntityManagerInterface;
use Novora\Demo\Entity\DemoAccount;
use Novora\UserCenterBundle\Password\PasswordChangeHandlerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** SQLite demonstration of an atomic compare-and-swap password update. */
final readonly class DemoPasswordChangeHandler implements PasswordChangeHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $manager,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    public function canChange(UserInterface $user): bool
    {
        return $user instanceof DemoAccount && $user->isEnabled() && null !== $user->getPassword();
    }

    public function rateLimitKey(UserInterface $user): string
    {
        if (!$user instanceof DemoAccount) {
            throw new \LogicException('Unexpected demo user type.');
        }

        return 'novora-demo:'.$user->getId();
    }

    public function change(UserInterface $user, #[\SensitiveParameter] string $currentPassword, #[\SensitiveParameter] string $newPassword): bool
    {
        if (!$user instanceof DemoAccount) {
            return false;
        }
        // Reload the persisted account; never verify against stale session state.
        $account = $this->manager->find(DemoAccount::class, $user->getId());
        if (!$account instanceof DemoAccount) {
            return false;
        }
        $this->manager->refresh($account);
        $oldHash = $account->getPassword();
        if (!$account->isEnabled() || null === $oldHash || !$this->hasher->isPasswordValid($account, $currentPassword)) {
            return false;
        }
        $newHash = $this->hasher->hashPassword($account, $newPassword);
        // This demo uses SQLite's case-sensitive hash equality. Other databases
        // must use binary equality or an appropriate transaction/row lock.
        $changed = $this->manager->createQuery(
            'UPDATE '.DemoAccount::class.' a SET a.passwordHash = :new WHERE a.id = :id AND a.passwordHash = :old AND a.enabled = true',
        )
            ->setParameter('new', $newHash)
            ->setParameter('id', $account->getId())
            ->setParameter('old', $oldHash)
            ->execute();

        return 1 === $changed;
    }
}
