<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

enum LifecycleOperation: string
{
    case Create = 'create';
    case Roles = 'roles';
    case Enable = 'enable';
    case Disable = 'disable';
    case Delete = 'delete';

    public function permission(): string
    {
        return match ($this) {
            self::Create => 'ROLE_USER_CENTER_CREATOR',
            self::Roles => 'ROLE_USER_CENTER_ROLE_MANAGER',
            self::Enable, self::Disable => 'ROLE_USER_CENTER_STATUS_MANAGER',
            self::Delete => 'ROLE_USER_CENTER_DELETER',
        };
    }
}
