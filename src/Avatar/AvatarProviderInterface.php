<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

use Novora\UserCenterBundle\Directory\UserRecord;

/** Host-owned, read-only provider. Return a trusted HTTPS or local image URL, or null. */
interface AvatarProviderInterface
{
    public function url(UserRecord $record): ?string;
}
