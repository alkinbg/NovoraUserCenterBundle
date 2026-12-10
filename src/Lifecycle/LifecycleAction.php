<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

use Novora\UserCenterBundle\Directory\UserRecord;

final readonly class LifecycleAction
{
    public function __construct(
        public LifecycleOperation $operation,
        public ?UserRecord $target = null,
    ) {
        if ((LifecycleOperation::Create === $operation) !== (null === $target)) {
            throw new \InvalidArgumentException('Only account creation may omit the target.');
        }
    }

    public function tokenId(): string
    {
        return 'novora_lifecycle_'.$this->operation->value.'_'.hash('sha256', $this->target?->id ?? '');
    }
}
