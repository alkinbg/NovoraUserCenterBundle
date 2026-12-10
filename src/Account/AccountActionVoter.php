<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Account;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/** @extends Voter<string, UserRecord|UserInterface> */
final class AccountActionVoter extends Voter
{
    public const string EDIT = 'NOVORA_USER_CENTER_EDIT';
    public const string IMPERSONATE = 'NOVORA_USER_CENTER_IMPERSONATE';

    public function __construct(
        private readonly DirectoryConfiguration $configuration,
        private readonly AccessDecisionManagerInterface $decisions,
        private readonly ?UserEditHandlerInterface $editor,
        private readonly ?ImpersonationAdapterInterface $impersonation,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (self::EDIT === $attribute && $subject instanceof UserRecord)
            || (self::IMPERSONATE === $attribute && $subject instanceof UserInterface);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof UserInterface || $token instanceof SwitchUserToken
            || !$this->decisions->decide($token, ['IS_AUTHENTICATED_FULLY'])
            || !$this->decisions->decide($token, [$this->configuration->accessRole])) {
            return false;
        }

        if (self::EDIT === $attribute && $subject instanceof UserRecord) {
            return null !== $this->editor
                && $this->decisions->decide($token, ['ROLE_USER_CENTER_EDITOR'])
                && $this->editor->canEdit($actor, $subject);
        }

        return self::IMPERSONATE === $attribute
            && $subject instanceof UserInterface
            && null !== $this->impersonation
            && $actor->getUserIdentifier() !== $subject->getUserIdentifier()
            && '_exit' !== $subject->getUserIdentifier()
            && $this->decisions->decide($token, ['ROLE_USER_CENTER_IMPERSONATOR'])
            && $this->impersonation->canImpersonate($actor, $subject);
    }
}
