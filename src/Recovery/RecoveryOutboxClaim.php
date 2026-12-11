<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

/** @internal Contains ciphertext, not the decrypted link or address. */
final readonly class RecoveryOutboxClaim
{
    public function __construct(
        public string $requestId,
        public string $leaseToken,
        #[\SensitiveParameter] public string $sealed,
        public int $expiresAt,
        public int $attempts,
    ) {
    }
}
