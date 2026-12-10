<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class SessionAdminAccess
{
    public function __construct(
        private AccountActions $accounts,
        private AuthorizationCheckerInterface $authorization,
        private ?SessionAccessPolicyInterface $policy,
    ) {
    }

    public function canView(UserRecord $target): bool
    {
        return null !== $this->policy
            && $this->authorization->isGranted('ROLE_USER_CENTER_SESSIONS_VIEW')
            && $this->policy->canView($this->accounts->actor(), $target);
    }

    public function canRevoke(UserRecord $target): bool
    {
        return null !== $this->policy
            && $this->canView($target)
            && $this->authorization->isGranted('ROLE_USER_CENTER_SESSIONS_REVOKE')
            && $this->policy->canRevoke($this->accounts->actor(), $target);
    }
}
