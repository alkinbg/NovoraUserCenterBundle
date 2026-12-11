<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

/** Operations that need only a stable target identity. */
final readonly class LifecycleTargetCommand implements LifecycleCommandInterface
{
    public function __construct(
        private LifecycleOperation $kind,
        private string $id,
    ) {
        if (!in_array($kind, [LifecycleOperation::Enable, LifecycleOperation::Disable, LifecycleOperation::Delete], true)
            || '' === $id || strlen($id) > 256 || !preg_match('//u', $id) || str_contains($id, "\0")) {
            throw new \InvalidArgumentException('Invalid target-only lifecycle command.');
        }
    }

    public function operation(): LifecycleOperation
    {
        return $this->kind;
    }

    public function targetId(): string
    {
        return $this->id;
    }
}
