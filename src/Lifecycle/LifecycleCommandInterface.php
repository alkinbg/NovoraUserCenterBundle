<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

/** A host-specific typed command; implementations should be immutable and contain no form or entity. */
interface LifecycleCommandInterface
{
    public function operation(): LifecycleOperation;

    public function targetId(): ?string;
}
