<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Novora\Demo\Entity\DemoAccount;
use Symfony\Component\Validator\Constraints as Assert;

final class DemoAccountDraft
{
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    public ?string $email = null;

    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    public ?string $displayName = null;

    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    public ?string $department = null;

    public ?string $plainPassword = null;

    public function account(int $id): DemoAccount
    {
        return new DemoAccount($id, strtolower(trim($this->email ?? '')), $this->displayName ?? '', $this->department ?? '', ['ROLE_USER'], false, new \DateTimeImmutable());
    }
}
