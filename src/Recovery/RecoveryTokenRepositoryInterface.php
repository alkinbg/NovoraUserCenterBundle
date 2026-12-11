<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Doctrine\DBAL\Connection;
use SymfonyCasts\Bundle\ResetPassword\Persistence\ResetPasswordRequestRepositoryInterface;

/** The connection must be the one actually used by every repository operation. */
interface RecoveryTokenRepositoryInterface extends ResetPasswordRequestRepositoryInterface
{
    public function connection(): Connection;
}
