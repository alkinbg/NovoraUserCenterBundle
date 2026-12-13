<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

/** Optional navigation in ascending ID order using the same scope and filters as search(). */
interface KeysetDirectoryInterface extends UserDirectoryInterface
{
    /** At most one exclusive ID boundary. Return null for malformed input. */
    public function slice(DirectoryQuery $query, ?string $after = null, ?string $before = null): ?DirectorySlice;
}
