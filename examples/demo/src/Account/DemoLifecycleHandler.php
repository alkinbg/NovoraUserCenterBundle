<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Novora\Demo\Entity\DemoAccount;
use Novora\Demo\Recovery\DemoResetPasswordRepository;
use Novora\UserCenterBundle\Lifecycle\LifecycleAction;
use Novora\UserCenterBundle\Lifecycle\LifecycleCommandInterface;
use Novora\UserCenterBundle\Lifecycle\LifecycleConflictException;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Lifecycle\LifecycleTargetCommand;
use Novora\UserCenterBundle\Lifecycle\UserLifecycleHandlerInterface;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Synthetic SQLite host policy. No privileged account can be mutated through
 * this handler. All lifecycle writes serialize on a shared database row.
 */
final readonly class DemoLifecycleHandler implements UserLifecycleHandlerInterface
{
    private const array DELEGATABLE_ROLES = ['ROLE_DEMO_REPORTS'];

    public function __construct(
        private EntityManagerInterface $manager,
        private UserPasswordHasherInterface $hasher,
        private PasswordPolicy $policy,
        private ValidatorInterface $validator,
        private DemoResetPasswordRepository $resetRequests,
    ) {
    }

    public function canPerform(UserInterface $actor, LifecycleAction $action): bool
    {
        return $actor instanceof DemoAccount && $this->canPerformOperation($actor, $action->operation, $this->resolve($action->target?->id));
    }

    private function canPerformOperation(DemoAccount $actor, LifecycleOperation $kind, ?DemoAccount $target): bool
    {
        if (!$actor->isEnabled()
            || !in_array('ROLE_USER_CENTER_ADMIN', $actor->getRoles(), true)
            || !in_array($kind->permission(), $actor->getRoles(), true)) {
            return false;
        }
        if (LifecycleOperation::Create === $kind) {
            return null === $target;
        }
        if (null === $target || $actor->getId() === $target->getId()
            || [] !== array_diff($target->getRoles(), ['ROLE_USER', ...self::DELEGATABLE_ROLES])) {
            return false;
        }

        return match ($kind) {
            LifecycleOperation::Roles => true,
            LifecycleOperation::Enable => !$target->isEnabled() && null !== $target->getPassword(),
            LifecycleOperation::Disable => $target->isEnabled(),
            LifecycleOperation::Delete => !$target->isEnabled(),
            default => false,
        };
    }

    public function execute(UserInterface $actor, #[\SensitiveParameter] LifecycleCommandInterface $command): string
    {
        if (!$actor instanceof DemoAccount || (!$command instanceof DemoCreateAccountCommand && !$command instanceof DemoRolesCommand && !$command instanceof LifecycleTargetCommand)) {
            throw new AccessDeniedException();
        }
        try {
            return $this->manager->wrapInTransaction(function () use ($actor, $command): string {
                $connection = $this->manager->getConnection();
                // SQLite acquires its write lock before reading actor/target state.
                if (1 !== $connection->executeStatement('UPDATE demo_lifecycle_guard SET next_id = next_id WHERE id = 1')) {
                    throw new \LogicException('The demo lifecycle sequence is missing.');
                }

                $freshActor = $this->manager->find(DemoAccount::class, $actor->getId());
                if (!$freshActor instanceof DemoAccount) {
                    throw new AccessDeniedException();
                }
                $this->manager->refresh($freshActor);
                $target = $this->resolve($command->targetId());
                if (null !== $target) {
                    $this->manager->refresh($target);
                }
                // Protect every privileged account, including all administrators,
                // in the serialized write, not just while rendering the form.
                if (!$this->canPerformOperation($freshActor, $command->operation(), $target)) {
                    throw new AccessDeniedException();
                }

                if ($command instanceof DemoCreateAccountCommand) {
                    if (count($this->validator->validate($command)) > 0) {
                        throw new LifecycleConflictException();
                    }
                    $next = (int) $connection->fetchOne('SELECT next_id FROM demo_lifecycle_guard WHERE id = 1');
                    $account = new DemoAccount($next, strtolower(trim($command->email)), $command->displayName, $command->department, ['ROLE_USER'], false, new \DateTimeImmutable());
                    if (count($this->validator->validate($command->plainPassword, $this->policy->constraints($account))) > 0
                        || null !== $this->manager->getRepository(DemoAccount::class)->findOneBy(['email' => $account->getUserIdentifier()])) {
                        throw new LifecycleConflictException();
                    }
                    $account->setPasswordHash($this->hasher->hashPassword($account, $command->plainPassword));
                    $connection->executeStatement('UPDATE demo_lifecycle_guard SET next_id = next_id + 1 WHERE id = 1');
                    $this->manager->persist($account);

                    return (string) $account->getId();
                }

                if (null === $target) {
                    throw new AccessDeniedException();
                }
                if ($command instanceof DemoRolesCommand && [] !== array_diff($command->roles, self::DELEGATABLE_ROLES)) {
                    throw new AccessDeniedException();
                }
                // Invalidate outstanding links when account privileges or eligibility change.
                $this->resetRequests->removeRequests($target);
                switch ($command->operation()) {
                    case LifecycleOperation::Roles:
                        if (!$command instanceof DemoRolesCommand) {
                            throw new AccessDeniedException();
                        }
                        $target->replaceRoles($command->roles);
                        break;
                    case LifecycleOperation::Enable:
                        $target->setEnabled(true);
                        break;
                    case LifecycleOperation::Disable:
                        $target->setEnabled(false);
                        break;
                    case LifecycleOperation::Delete:
                        $this->manager->remove($target);
                        break;
                    case LifecycleOperation::Create:
                        throw new \LogicException('Creation was already handled.');
                }

                return (string) $target->getId();
            });
        } catch (UniqueConstraintViolationException) {
            throw new LifecycleConflictException();
        }
    }

    private function resolve(?string $id): ?DemoAccount
    {
        $number = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $number || (string) $number !== $id) {
            return null;
        }

        return $this->manager->find(DemoAccount::class, $number);
    }
}
