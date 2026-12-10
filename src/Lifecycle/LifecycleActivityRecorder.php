<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

use Novora\UserCenterBundle\Activity\ActivityIdentityResolverInterface;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Best-effort observation of committed administrative operations. */
final readonly class LifecycleActivityRecorder
{
    public function __construct(
        private ?ActivityStore $store,
        private ?ActivityIdentityResolverInterface $identities,
        private ?LoggerInterface $logger,
    ) {
    }

    public function record(UserInterface $actor, LifecycleOperation $operation, string $id): void
    {
        if (null === $this->store || null === $this->identities) {
            return;
        }

        try {
            $actorId = $this->identities->resolve($actor);
            if (null === $actorId) {
                return;
            }
            $type = match ($operation) {
                LifecycleOperation::Create => ActivityType::AccountCreated,
                LifecycleOperation::Roles => ActivityType::RolesChanged,
                LifecycleOperation::Enable => ActivityType::AccountEnabled,
                LifecycleOperation::Disable => ActivityType::AccountDisabled,
                LifecycleOperation::Delete => ActivityType::AccountDeleted,
            };
            $this->store->record($id, $type, time(), $actorId);
        } catch (\Throwable $exception) {
            $this->logger?->warning('Novora lifecycle activity recording failed.', ['exception_type' => $exception::class]);
        }
    }
}
