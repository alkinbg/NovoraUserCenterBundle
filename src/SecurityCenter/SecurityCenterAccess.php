<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\SecurityCenter;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Session\SessionAdminAccess;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class SecurityCenterAccess
{
    public function __construct(
        private DirectoryConfiguration $configuration,
        private AuthorizationCheckerInterface $authorization,
        private ?SessionAdminAccess $sessionAdmin,
    ) {
    }

    /** This role explicitly grants source-wide security visibility, not tenant-local visibility. */
    public function canView(): bool
    {
        return $this->authorization->isGranted('IS_AUTHENTICATED_FULLY')
            && $this->authorization->isGranted($this->configuration->accessRole)
            && $this->authorization->isGranted('ROLE_USER_CENTER_SECURITY')
            && !$this->authorization->isGranted('IS_IMPERSONATOR');
    }

    public function canViewActivity(): bool
    {
        return $this->canView() && $this->authorization->isGranted('ROLE_USER_CENTER_ACTIVITY');
    }

    public function canViewRisk(): bool
    {
        return $this->canView() && $this->authorization->isGranted('ROLE_USER_CENTER_RISK');
    }

    public function canViewSessions(?UserRecord $target): bool
    {
        return $this->canView() && $this->authorization->isGranted('ROLE_USER_CENTER_SESSIONS_VIEW')
            && (null === $target || ($this->sessionAdmin?->canView($target) ?? false));
    }
}
