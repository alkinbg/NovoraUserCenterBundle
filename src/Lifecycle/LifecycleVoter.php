<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/** @extends Voter<string, LifecycleAction> */
final class LifecycleVoter extends Voter
{
    public const string PERFORM = 'NOVORA_USER_CENTER_LIFECYCLE';

    /** @param list<string> $enabled */
    public function __construct(
        private readonly DirectoryConfiguration $configuration,
        private readonly AccessDecisionManagerInterface $decisions,
        private readonly ?UserLifecycleHandlerInterface $handler,
        private readonly array $enabled,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::PERFORM === $attribute && $subject instanceof LifecycleAction;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();

        return $subject instanceof LifecycleAction
            && $actor instanceof UserInterface
            && !$token instanceof SwitchUserToken
            && null !== $this->handler
            && in_array($subject->operation->value, $this->enabled, true)
            && $this->decisions->decide($token, ['IS_AUTHENTICATED_FULLY'])
            && $this->decisions->decide($token, [$this->configuration->accessRole])
            && $this->decisions->decide($token, [$subject->operation->permission()])
            && $this->handler->canPerform($actor, $subject);
    }
}
