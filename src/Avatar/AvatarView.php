<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

final readonly class AvatarView
{
    public function __construct(
        public string $initials,
        public ?string $url = null,
    ) {
    }
}
