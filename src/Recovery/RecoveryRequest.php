<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

/** Contains a submitted identifier, never a password or a reset token. */
final readonly class RecoveryRequest
{
    public function __construct(#[\SensitiveParameter] public string $identifier)
    {
        if ('' === trim($identifier) || strlen($identifier) > 256 || !preg_match('//u', $identifier)
            || preg_match('/[\x00-\x1f\x7f]/', $identifier)) {
            throw new \InvalidArgumentException('Invalid recovery identifier.');
        }
    }
}
