<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

/** Optional exact ID lookup under the same viewer and tenant scope as find(). */
interface BatchUserDirectoryInterface extends UserDirectoryInterface
{
    /**
     * @param list<string> $ids At most 100 stable IDs
     *
     * @return list<string> Visible IDs only, without aliases
     */
    public function visibleIds(array $ids): array;
}
