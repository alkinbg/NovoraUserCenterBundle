<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\Security\Core\User\UserInterface;

/** Host policy for scoped administrative reads and revocation. */
interface SessionAccessPolicyInterface
{
    public function canView(UserInterface $actor, UserRecord $target): bool;

    public function canRevoke(UserInterface $actor, UserRecord $target): bool;
}
