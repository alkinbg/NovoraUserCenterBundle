<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordRequestInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordRequestTrait;

#[ORM\Entity(repositoryClass: RecoveryTokenRepository::class)]
#[ORM\Table(name: 'fixture_recovery_token')]
#[ORM\UniqueConstraint(name: 'fixture_recovery_selector', columns: ['selector'])]
class RecoveryToken implements ResetPasswordRequestInterface
{
    use ResetPasswordRequestTrait;

    #[ORM\Id, ORM\Column(length: 32)]
    private string $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: RecoveryAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private RecoveryAccount $user,
        \DateTimeInterface $expiresAt,
        string $selector,
        #[\SensitiveParameter] string $hashedToken,
    ) {
        $this->id = bin2hex(random_bytes(16));
        $this->initialize($expiresAt, $selector, $hashedToken);
    }

    public function getUser(): RecoveryAccount
    {
        return $this->user;
    }
}
