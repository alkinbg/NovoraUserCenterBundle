<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Symfony\Component\Validator\Constraints as Assert;

final class DemoProfile
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        public ?string $displayName,
        #[Assert\NotBlank]
        #[Assert\Length(max: 100)]
        public ?string $department,
    ) {
    }
}
