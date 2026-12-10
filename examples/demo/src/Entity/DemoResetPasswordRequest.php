<?php

declare(strict_types=1);

namespace Novora\Demo\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Novora\Demo\Recovery\DemoResetPasswordRepository;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordRequestInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordRequestTrait;

#[ORM\Entity(repositoryClass: DemoResetPasswordRepository::class)]
#[ORM\Table(name: 'demo_reset_requests')]
#[ORM\UniqueConstraint(name: 'demo_reset_selector', columns: ['selector'])]
#[ORM\AttributeOverrides([
    new ORM\AttributeOverride(name: 'expiresAt', column: new ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)),
])]
class DemoResetPasswordRequest implements ResetPasswordRequestInterface
{
    use ResetPasswordRequestTrait;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: DemoAccount::class)]
        #[ORM\JoinColumn(name: 'account_id', nullable: false, onDelete: 'CASCADE')]
        private DemoAccount $user,
        \DateTimeInterface $expiresAt,
        string $selector,
        #[\SensitiveParameter] string $hashedToken,
    ) {
        $this->initialize($expiresAt, $selector, $hashedToken);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): DemoAccount
    {
        return $this->user;
    }
}
