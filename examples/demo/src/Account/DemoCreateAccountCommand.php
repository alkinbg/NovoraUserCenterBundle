<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Novora\UserCenterBundle\Lifecycle\LifecycleCommandInterface;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class DemoCreateAccountCommand implements LifecycleCommandInterface
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: 180)]
        public string $email,
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        public string $displayName,
        #[Assert\NotBlank]
        #[Assert\Length(max: 100)]
        public string $department,
        #[\SensitiveParameter]
        public string $plainPassword,
    ) {
    }

    public function operation(): LifecycleOperation
    {
        return LifecycleOperation::Create;
    }

    public function targetId(): ?string
    {
        return null;
    }
}
