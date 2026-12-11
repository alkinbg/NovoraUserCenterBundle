<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

/**
 * A read-side port. Adapters must enforce the host's scope (including tenant
 * restrictions), and return only explicitly approved display fields.
 */
interface UserDirectoryInterface
{
    public function search(DirectoryQuery $query): DirectoryPage;

    /** Resolve an exact, case-sensitive stable directory ID within the viewer's scope. */
    public function find(string $id): ?UserRecord;
}
