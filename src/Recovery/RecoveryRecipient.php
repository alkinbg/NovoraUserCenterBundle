<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Symfony\Component\Security\Core\User\UserInterface;

final readonly class RecoveryRecipient
{
    public function __construct(
        public UserInterface $user,
        #[\SensitiveParameter]
        public string $email,
    ) {
        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid stored recovery address.');
        }
    }
}
