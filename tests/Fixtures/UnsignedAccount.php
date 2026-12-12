<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'unsigned_accounts')]
class UnsignedAccount
{
    #[ORM\Id, ORM\Column(type: 'integer', options: ['unsigned' => true])]
    public int|string $id;

    #[ORM\Column(length: 32)]
    public string $name;
}
