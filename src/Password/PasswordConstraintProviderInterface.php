<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Password;

use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraint;

/** Additional host-specific constraints. Messages must never expose the password. */
interface PasswordConstraintProviderInterface
{
    /** @return list<Constraint> */
    public function constraints(UserInterface $user): array;
}
