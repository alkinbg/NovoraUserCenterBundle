<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

/** Optional aggregate using exactly the same visibility scope as search(). */
interface DirectorySummaryInterface extends UserDirectoryInterface
{
    /** @return array{total: int, active: ?int, disabled: ?int} */
    public function accountSummary(): array;
}
