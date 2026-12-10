<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

/** Optional host-owned provider; prefer a local IP database and bounded lookup time. */
interface GeoLocationProviderInterface
{
    public function locate(#[\SensitiveParameter] string $ip): ?RiskLocation;
}
