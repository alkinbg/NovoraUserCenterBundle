<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Return the exact stable, scoped directory ID for an eligible account.
 * Return null to deny self-service. Never reuse IDs for different accounts.
 */
interface AvatarIdentityResolverInterface
{
    public function resolve(UserInterface $user): ?string;
}
