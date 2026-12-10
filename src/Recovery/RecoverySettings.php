<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

final readonly class RecoverySettings
{
    public function __construct(
        public string $publicOrigin,
        public string $sender,
        public string $loginRoute,
        public string $locale = 'en',
    ) {
        $parts = parse_url($publicOrigin);
        if (false === filter_var($publicOrigin, FILTER_VALIDATE_URL) || false === $parts
            || 'https' !== ($parts['scheme'] ?? null) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['path'])
            || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f\\\\]/', $publicOrigin)) {
            throw new \InvalidArgumentException('Recovery requires an explicit HTTPS origin without a path, credentials or trailing slash.');
        }
        if (false === filter_var($sender, FILTER_VALIDATE_EMAIL) || '' === trim($loginRoute)
            || !preg_match('/\A[a-zA-Z0-9_-]{2,20}\z/', $locale)) {
            throw new \InvalidArgumentException('Recovery requires a valid sender, login route and locale.');
        }
    }

    public function localPath(string $path): string
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')
            || preg_match('/[\x00-\x20\x7f\\\\]/', $path)) {
            throw new \LogicException('Recovery routes must resolve to local paths.');
        }

        return $path;
    }
}
