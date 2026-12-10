<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

final readonly class SessionRecord
{
    public function __construct(
        public string $reference,
        public string $subjectKey,
        public SessionClient $client,
        public int $createdAt,
        public int $lastSeen,
        public int $expiresAt,
    ) {
    }

    public static function validReference(mixed $reference): bool
    {
        return is_string($reference) && 1 === preg_match('/\A[0-9a-f]{32}\z/', $reference);
    }
}
