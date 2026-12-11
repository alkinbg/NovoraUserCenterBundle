<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

/** @internal Plaintext only in the delivery process; never serialize or log this object. */
final readonly class RecoveryDeliveryPayload
{
    public function __construct(
        #[\SensitiveParameter] public string $email,
        #[\SensitiveParameter] public string $token,
        public int $expiresAt,
    ) {
        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)
            || !preg_match('/\A[A-Za-z0-9]{40}\z/', $token) || $expiresAt < 1) {
            throw new \InvalidArgumentException('Invalid recovery delivery payload.');
        }
    }
}
