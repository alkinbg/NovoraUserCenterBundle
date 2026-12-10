<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'staff_directory')]
class Employee
{
    public function __construct(
        #[ORM\Id, ORM\Column(length: 36)]
        public string $staffKey,
        #[ORM\Column(length: 20)]
        public string $personnelNumber,
        #[ORM\Column(length: 120)]
        public string $displayName,
        #[ORM\Column]
        public bool $active,
        #[ORM\Column(length: 120)]
        public string $department,
    ) {
    }
}
