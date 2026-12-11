<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'guid_accounts')]
class GuidAccount
{
    public function __construct(
        #[ORM\Id, ORM\Column(type: 'guid')]
        public string $id,
        #[ORM\Column(length: 120)]
        public string $name,
    ) {
    }
}
