<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Novora\UserCenterBundle\Lifecycle\LifecycleCommandInterface;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;

final readonly class DemoRolesCommand implements LifecycleCommandInterface
{
    /** @param list<string> $roles */
    public function __construct(
        private string $id,
        public array $roles,
    ) {
        if ('' === $id || !array_is_list($roles)) {
            throw new \InvalidArgumentException('Invalid role assignment command.');
        }
        foreach ($roles as $role) {
            if (!is_string($role) || '' === $role) {
                throw new \InvalidArgumentException('Invalid role assignment command.');
            }
        }
    }

    public function operation(): LifecycleOperation
    {
        return LifecycleOperation::Roles;
    }

    public function targetId(): string
    {
        return $this->id;
    }
}
