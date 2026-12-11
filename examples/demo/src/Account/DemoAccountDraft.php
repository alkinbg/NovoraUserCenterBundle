<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Novora\Demo\Entity\DemoAccount;

final class DemoAccountDraft
{
    public ?string $email = null;

    public ?string $displayName = null;

    public ?string $department = null;

    public ?string $plainPassword = null;

    public function command(): DemoCreateAccountCommand
    {
        return new DemoCreateAccountCommand($this->email ?? '', $this->displayName ?? '', $this->department ?? '', $this->plainPassword ?? '');
    }

    public function account(int $id): DemoAccount
    {
        return new DemoAccount($id, strtolower(trim($this->email ?? '')), $this->displayName ?? '', $this->department ?? '', ['ROLE_USER'], false, new \DateTimeImmutable());
    }
}
