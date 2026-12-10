<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Account;

use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Resolve stable directory IDs to the host's authentication identity.
 * The policy is evaluated against the actual firewall-loaded target, not a
 * submitted ID, and must enforce tenant boundaries and protected accounts.
 */
interface ImpersonationAdapterInterface
{
    public function resolve(UserRecord $record): ?UserInterface;

    public function canImpersonate(UserInterface $actor, UserInterface $target): bool;
}
