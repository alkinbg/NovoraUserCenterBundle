<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

/** A page without a total. Use previous as the before ID and next as the after ID. */
final readonly class DirectorySlice
{
    /** @param list<UserRecord> $items */
    public function __construct(
        public array $items,
        public ?string $previous,
        public ?string $next,
    ) {
    }
}
