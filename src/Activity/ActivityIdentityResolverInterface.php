<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Activity;

use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Return the exact stable directory ID, or null if the identity is outside
 * the configured source. Prefer opaque IDs, not emails or login names.
 * Never return a submitted login identifier for an unknown account.
 */
interface ActivityIdentityResolverInterface
{
    public function resolve(UserInterface $user): ?string;

    public function resolveFailedLogin(LoginFailureEvent $event): ?string;
}
