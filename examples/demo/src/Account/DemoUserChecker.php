<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Novora\Demo\Entity\DemoAccount;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Account status is enforced by the host firewall, not just displayed in a grid. */
final class DemoUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof DemoAccount && !$user->isEnabled()) {
            throw new DisabledException('Account unavailable.');
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        $this->checkPreAuth($user);
    }
}
