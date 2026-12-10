<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Novora\Demo\Entity\DemoAccount;
use Novora\UserCenterBundle\Avatar\AvatarIdentityResolverInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** The demo permits only enabled accounts to manage their own local avatar. */
final class DemoAvatarIdentityResolver implements AvatarIdentityResolverInterface
{
    public function resolve(UserInterface $user): ?string
    {
        return $user instanceof DemoAccount && $user->isEnabled() ? (string) $user->getId() : null;
    }
}
