<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Activity;

final class ActivityIdentity
{
    public static function key(string $id): string
    {
        if ('' === $id || strlen($id) > 256 || !preg_match('//u', $id) || str_contains($id, "\0")) {
            throw new \InvalidArgumentException('Activity identity must be a non-empty stable UTF-8 directory ID of at most 256 bytes.');
        }

        // Canonical, case-sensitive equality on every supported database collation.
        // This is pseudonymization, not anonymization.
        return hash('sha256', $id);
    }
}
