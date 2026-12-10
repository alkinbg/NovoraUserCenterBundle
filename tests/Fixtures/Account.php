<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'accounts')]
class Account
{
    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Id, ORM\Column(type: 'integer')]
        public int $id,
        #[ORM\Column(length: 120)]
        public string $email,
        #[ORM\Column(length: 120)]
        public string $fullName,
        #[ORM\Column]
        public bool $enabled,
        #[ORM\Column(type: 'json')]
        public array $roles,
        #[ORM\Column(length: 255)]
        private string $passwordHash = 'fixture-not-a-real-password',
    ) {
    }
}
