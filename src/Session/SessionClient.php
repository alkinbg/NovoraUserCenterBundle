<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

/** Untrusted user-agent hints, reduced to a fixed vocabulary before persistence. */
final readonly class SessionClient
{
    public function __construct(
        public string $browser,
        public string $platform,
        public string $device,
    ) {
        if (!in_array($browser, ['Edge', 'Opera', 'Firefox', 'Chrome', 'Safari', 'Unknown'], true)
            || !in_array($platform, ['Windows', 'macOS', 'Linux', 'Android', 'iOS', 'ChromeOS', 'Unknown'], true)
            || !in_array($device, ['Desktop', 'Mobile', 'Tablet', 'Unknown'], true)) {
            throw new \InvalidArgumentException('Invalid session client labels.');
        }
    }

    public static function fromUserAgent(?string $userAgent): self
    {
        $agent = strtolower(substr($userAgent ?? '', 0, 2048));
        $browser = match (true) {
            str_contains($agent, 'edg/'), str_contains($agent, 'edga/'), str_contains($agent, 'edgios/') => 'Edge',
            str_contains($agent, 'opr/'), str_contains($agent, 'opera') => 'Opera',
            str_contains($agent, 'firefox/'), str_contains($agent, 'fxios/') => 'Firefox',
            str_contains($agent, 'chrome/'), str_contains($agent, 'crios/') => 'Chrome',
            str_contains($agent, 'safari/') => 'Safari',
            default => 'Unknown',
        };
        $platform = match (true) {
            str_contains($agent, 'iphone'), str_contains($agent, 'ipad'), str_contains($agent, 'ipod') => 'iOS',
            str_contains($agent, 'android') => 'Android',
            str_contains($agent, 'windows') => 'Windows',
            str_contains($agent, 'cros ') => 'ChromeOS',
            str_contains($agent, 'macintosh'), str_contains($agent, 'mac os x') => 'macOS',
            str_contains($agent, 'linux') => 'Linux',
            default => 'Unknown',
        };
        $device = match (true) {
            str_contains($agent, 'ipad'), str_contains($agent, 'tablet'), 'Android' === $platform && !str_contains($agent, 'mobile') => 'Tablet',
            str_contains($agent, 'mobile'), 'Android' === $platform, 'iOS' === $platform => 'Mobile',
            'Unknown' !== $platform => 'Desktop',
            default => 'Unknown',
        };

        return new self($browser, $platform, $device);
    }
}
