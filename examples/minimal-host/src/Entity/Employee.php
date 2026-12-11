<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Existing host model; no dependency on Novora. */
#[ORM\Entity]
#[ORM\Table(name: 'employees')]
class Employee implements UserInterface, PasswordAuthenticatedUserInterface
{
    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Id, ORM\Column(length: 32)]
        private string $employeeId,
        #[ORM\Column(length: 32, unique: true)]
        private string $personnelNumber,
        #[ORM\Column(length: 120)]
        private string $displayName,
        #[ORM\Column(length: 80)]
        private string $department,
        #[ORM\Column]
        private bool $active,
        #[ORM\Column(type: 'json')]
        private array $roles,
        #[ORM\Column(length: 255)]
        private string $passwordHash,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->personnelNumber;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getPassword(): ?string
    {
        return $this->passwordHash;
    }

    // Retained for Symfony 7.4 compatibility.
    public function eraseCredentials(): void
    {
    }
}
