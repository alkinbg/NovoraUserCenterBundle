<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

use Symfony\Component\Security\Core\User\UserInterface;

/** Return the exact stable directory ID of a managed authentication identity. */
interface SessionIdentityResolverInterface
{
    public function resolve(UserInterface $user): ?string;
}
