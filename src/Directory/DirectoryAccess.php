<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** @internal Common request-context authorization, before directory or account lookup. */
final readonly class DirectoryAccess
{
    public function __construct(
        private DirectoryConfiguration $configuration,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    public function isGranted(): bool
    {
        return $this->authorization->isGranted('IS_AUTHENTICATED_FULLY')
            && $this->authorization->isGranted($this->configuration->accessRole)
            && !$this->authorization->isGranted('IS_IMPERSONATOR');
    }

    public function requireGranted(): void
    {
        if (!$this->isGranted()) {
            throw new AccessDeniedException();
        }
    }
}
