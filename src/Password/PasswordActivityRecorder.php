<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Password;

use Novora\UserCenterBundle\Activity\ActivityIdentityResolverInterface;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Explicit integration for host-owned password workflows; never receives secrets. */
final readonly class PasswordActivityRecorder
{
    public function __construct(
        private ?ActivityStore $store,
        private ?ActivityIdentityResolverInterface $identities,
        private ?LoggerInterface $logger,
    ) {
    }

    /**
     * Report a known-account request, an actual issuance or a committed change.
     * Call once per operation, after persistence where applicable.
     */
    public function record(UserInterface $user, PasswordOperation $operation, ?UserInterface $actor = null): void
    {
        if (null === $this->store || null === $this->identities) {
            return;
        }

        try {
            $id = $this->identities->resolve($user);
            $actorId = null === $actor ? null : $this->identities->resolve($actor);
            if (null === $id || (PasswordOperation::AdminChanged === $operation && null === $actorId)) {
                return;
            }
            $this->store->record($id, ActivityType::from($operation->value), time(), $actorId);
        } catch (\Throwable $exception) {
            // Telemetry must not turn a committed password change into a reported failure.
            $this->logger?->warning('Novora password activity recording failed.', ['exception_type' => $exception::class]);
        }
    }
}
