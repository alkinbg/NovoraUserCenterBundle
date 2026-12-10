<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

use Novora\UserCenterBundle\Activity\ActivityIdentity;

final readonly class RiskKeys
{
    public function __construct(
        private RiskConfiguration $configuration,
        #[\SensitiveParameter]
        private string $secret,
    ) {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('Risk correlation requires a dedicated secret of at least 32 bytes.');
        }
    }

    public static function valid(?string $key): bool
    {
        return null === $key || 1 === preg_match('/\A[0-9a-f]{64}\z/', $key);
    }

    public function target(?string $id, #[\SensitiveParameter] ?string $submitted): ?string
    {
        if (null !== $id) {
            return $this->digest('account', ActivityIdentity::key($id));
        }
        if (null === $submitted || strlen($submitted) > 256 || !preg_match('//u', $submitted)
            || preg_match('/[\x00-\x1f\x7f]/', $submitted) || '' === trim($submitted)) {
            return null;
        }

        return $this->digest('submitted', mb_strtolower(trim($submitted)));
    }

    public static function normalizeIp(?string $ip): ?string
    {
        if (null === $ip || false === filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        $bytes = inet_pton($ip);
        if (false === $bytes) {
            return null;
        }
        if (16 === strlen($bytes) && str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            $bytes = substr($bytes, 12);
        }
        $normalized = inet_ntop($bytes);

        return false === $normalized ? null : $normalized;
    }

    public function client(#[\SensitiveParameter] ?string $ip): ?string
    {
        $ip = self::normalizeIp($ip);

        return null === $ip ? null : $this->digest('client', $ip);
    }

    public function profile(string $profile): string
    {
        return $this->digest('profile', $profile);
    }

    private function digest(string $domain, #[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', $this->configuration->source."\0".$domain."\0".$value, $this->secret);
    }
}
