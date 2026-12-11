<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

/** Contains a submitted identifier, never a password or a reset token. */
final readonly class RecoveryRequest
{
    public const int MAX_AGE = 3600;

    public string $id;
    public int $requestedAt;

    public function __construct(
        #[\SensitiveParameter] public string $identifier,
        ?string $id = null,
        ?int $requestedAt = null,
    ) {
        if ('' === trim($identifier) || strlen($identifier) > 256 || !preg_match('//u', $identifier)
            || preg_match('/[\x00-\x1f\x7f]/', $identifier)) {
            throw new \InvalidArgumentException('Invalid recovery identifier.');
        }
        $this->id = $id ?? bin2hex(random_bytes(16));
        $this->requestedAt = $requestedAt ?? time();
        if (!preg_match('/\A[a-f0-9]{32}\z/', $this->id) || $this->requestedAt < 1) {
            throw new \InvalidArgumentException('Invalid recovery request metadata.');
        }
    }

    public function isCurrent(int $now): bool
    {
        return $this->requestedAt <= $now + 60 && $this->requestedAt > $now - self::MAX_AGE;
    }
}
