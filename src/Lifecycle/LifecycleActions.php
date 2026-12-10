<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class LifecycleActions
{
    /** @param list<string> $enabled */
    public function __construct(
        private AuthorizationCheckerInterface $authorization,
        private array $enabled,
    ) {
    }

    public function isEnabled(LifecycleOperation $operation): bool
    {
        return in_array($operation->value, $this->enabled, true);
    }

    public function canPerform(LifecycleAction $action): bool
    {
        return $this->isEnabled($action->operation)
            && $this->authorization->isGranted(LifecycleVoter::PERFORM, $action);
    }

    /** @return list<LifecycleOperation> */
    public function available(UserRecord $record): array
    {
        $result = [];
        foreach (LifecycleOperation::cases() as $operation) {
            if (LifecycleOperation::Create !== $operation && $this->canPerform(new LifecycleAction($operation, $record))) {
                $result[] = $operation;
            }
        }

        return $result;
    }
}
