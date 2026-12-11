<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'fixture_recovery_account')]
class RecoveryAccount implements UserInterface, PasswordAuthenticatedUserInterface
{
    public function __construct(
        #[ORM\Id, ORM\Column]
        public int $id,
        #[ORM\Column(length: 180)]
        public string $email,
        #[ORM\Column(name: 'password_hash', length: 255)]
        public string $passwordHash,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function eraseCredentials(): void
    {
    }
}
