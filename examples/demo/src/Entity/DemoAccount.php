<?php

declare(strict_types=1);

namespace Novora\Demo\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** A host-owned model; it does not extend or implement a Novora-specific contract. */
#[ORM\Entity]
#[ORM\Table(name: 'demo_accounts')]
class DemoAccount implements UserInterface, PasswordAuthenticatedUserInterface
{
    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Id, ORM\Column]
        public readonly int $id,
        #[ORM\Column(length: 180, unique: true)]
        public readonly string $email,
        #[ORM\Column(length: 120)]
        public string $displayName,
        #[ORM\Column(length: 100)]
        public string $department,
        #[ORM\Column(type: 'json')]
        private array $roles,
        #[ORM\Column]
        public readonly bool $enabled,
        #[ORM\Column(type: 'datetime_immutable')]
        public readonly \DateTimeImmutable $registeredAt,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $passwordHash = null,
    ) {
    }

    public function updateProfile(string $displayName, string $department): void
    {
        $this->displayName = $displayName;
        $this->department = $department;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, 'ROLE_USER']));
    }

    public function getPassword(): ?string
    {
        return $this->passwordHash;
    }

    public function setPasswordHash(string $passwordHash): void
    {
        $this->passwordHash = $passwordHash;
    }

    public function eraseCredentials(): void
    {
        // Required by older Symfony UserInterface versions; no plaintext is stored.
    }
}
