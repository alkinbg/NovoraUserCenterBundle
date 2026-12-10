<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Activity;

final readonly class ActivityConfiguration
{
    /** @param array<array-key, string> $firewalls */
    public function __construct(
        public string $source,
        public array $firewalls,
        public int $onlineWindow = 300,
        public int $writeInterval = 60,
        public int $retentionDays = 30,
        public int $historyLimit = 25,
    ) {
        if (!preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $source)) {
            throw new \InvalidArgumentException('Activity source must be a stable lowercase ASCII namespace of at most 64 characters.');
        }
        if ([] === $firewalls || !array_is_list($firewalls) || count(array_unique($firewalls)) !== count($firewalls)) {
            throw new \InvalidArgumentException('Configure distinct activity firewalls.');
        }
        foreach ($firewalls as $firewall) {
            if (!preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/', $firewall)) {
                throw new \InvalidArgumentException('Invalid activity firewall name.');
            }
        }
        if ($writeInterval < 10 || $onlineWindow <= $writeInterval || $onlineWindow > 3600
            || $retentionDays < 1 || $retentionDays > 365 || $historyLimit < 1 || $historyLimit > 100) {
            throw new \InvalidArgumentException('Invalid activity timing or history limit.');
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
