<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Account;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class AccountActions
{
    public function __construct(
        private DirectoryConfiguration $configuration,
        private AuthorizationCheckerInterface $authorization,
        private TokenStorageInterface $tokens,
        private ?UserEditHandlerInterface $editor,
        private ?ImpersonationAdapterInterface $impersonation,
    ) {
    }

    public function requireDirectoryAccess(): void
    {
        if (!$this->authorization->isGranted('IS_AUTHENTICATED_FULLY')
            || !$this->authorization->isGranted($this->configuration->accessRole)
            || $this->authorization->isGranted('IS_IMPERSONATOR')) {
            throw new AccessDeniedException();
        }
    }

    public function actor(): UserInterface
    {
        return $this->tokens->getToken()?->getUser() ?? throw new AccessDeniedException();
    }

    public function canEdit(UserRecord $target): bool
    {
        return null !== $this->editor && $this->authorization->isGranted(AccountActionVoter::EDIT, $target);
    }

    public function switchIdentifier(UserRecord $target): ?string
    {
        if (null === $this->impersonation || !$this->authorization->isGranted('ROLE_USER_CENTER_IMPERSONATOR')) {
            return null;
        }
        $user = $this->impersonation->resolve($target);
        if (null === $user || !$this->authorization->isGranted(AccountActionVoter::IMPERSONATE, $user)) {
            return null;
        }

        return $user->getUserIdentifier();
    }
}
