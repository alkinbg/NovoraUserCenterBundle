<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

final readonly class SessionConfiguration
{
    public function __construct(
        public string $source,
        public string $firewall,
        public int $idleTimeout = 3600,
        public int $maximumLifetime = 604800,
        public int $writeInterval = 60,
        public int $listLimit = 50,
    ) {
        if (!preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $source)
            || !preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/', $firewall)) {
            throw new \InvalidArgumentException('Sessions require a stable source and one stateful firewall.');
        }
        if ($idleTimeout < 60 || $maximumLifetime < $idleTimeout || $maximumLifetime > 2592000
            || $writeInterval < 10 || $writeInterval >= $idleTimeout || $listLimit < 1 || $listLimit > 100) {
            throw new \InvalidArgumentException('Invalid session timing or list limit.');
        }
    }

    public function sessionKey(): string
    {
        return '_novora_managed_session_'.hash('sha256', $this->source."\0".$this->firewall);
    }

    public function requestKey(): string
    {
        return $this->sessionKey().'_checked';
    }
}
