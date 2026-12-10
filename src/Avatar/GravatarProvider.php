<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

use Novora\UserCenterBundle\Directory\UserRecord;

final readonly class GravatarProvider implements AvatarProviderInterface
{
    public function __construct(private string $emailColumn)
    {
    }

    public function url(UserRecord $record): ?string
    {
        $email = $record->values[$this->emailColumn] ?? null;
        if (!is_string($email) || false === filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return 'https://gravatar.com/avatar/'.hash('sha256', strtolower(trim($email))).'?s=256&d=blank&r=g';
    }
}
