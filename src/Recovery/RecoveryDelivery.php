<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;

final readonly class RecoveryDelivery
{
    public function __construct(
        public RecoveryRecipient $recipient,
        #[\SensitiveParameter]
        public ResetPasswordToken $token,
    ) {
    }
}
