<?php

declare(strict_types=1);

namespace Novora\Demo\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** A host-owned model; it does not extend or implement a Novora-specific contract. */
#[ORM\Entity]
#[ORM\Table(name: 'demo_accounts')]
class DemoAccount implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Id, ORM\Column]
        private int $id,
        #[ORM\Column(length: 180, unique: true)]
        private string $email,
        #[ORM\Column(length: 120)]
        private string $displayName,
        #[ORM\Column(length: 100)]
        private string $department,
        #[ORM\Column(type: 'json')]
        private array $roles,
        #[ORM\Column]
        private bool $enabled,
        #[ORM\Column(type: 'datetime_immutable')]
        private \DateTimeImmutable $registeredAt,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $passwordHash = null,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function getDepartment(): string
    {
        return $this->department;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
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

    /** @param list<string> $roles */
    public function replaceRoles(array $roles): void
    {
        $this->roles = array_values(array_unique($roles));
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $this->id === $user->id
            && $this->enabled && $user->enabled
            && $this->email === $user->email
            && $this->passwordHash === $user->passwordHash
            && count($this->getRoles()) === count($user->getRoles())
            && [] === array_diff($this->getRoles(), $user->getRoles());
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
