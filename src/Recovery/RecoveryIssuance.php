<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Symfony\Component\Security\Core\User\UserInterface;

/** @internal Committed issuance outcome; not suitable for serialization or logging. */
final readonly class RecoveryIssuance
{
    public function __construct(
        public ?UserInterface $known,
        #[\SensitiveParameter] public ?RecoveryDelivery $delivery,
    ) {
    }
}
