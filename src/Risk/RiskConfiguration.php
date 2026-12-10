<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

final readonly class RiskConfiguration
{
    /** @param array<array-key, string> $firewalls */
    public function __construct(
        public string $source,
        public array $firewalls,
        public int $retentionDays = 30,
    ) {
        if (!preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $source)
            || [] === $firewalls || !array_is_list($firewalls) || count(array_unique($firewalls)) !== count($firewalls)
            || $retentionDays < 1 || $retentionDays > 365) {
            throw new \InvalidArgumentException('Invalid risk source, firewall list or retention.');
        }
        foreach ($firewalls as $firewall) {
            if (!preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/', $firewall)) {
                throw new \InvalidArgumentException('Invalid risk firewall name.');
            }
        }
    }

    public function cutoff(int $now): int
    {
        return $now - $this->retentionDays * 86400;
    }

    public function tracks(string $firewall): bool
    {
        return in_array($firewall, $this->firewalls, true);
    }
}
