<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

final readonly class DirectoryPage
{
    public int $pageCount;

    /** @param list<UserRecord> $items */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $pageSize,
    ) {
        if ($total < 0 || $page < 1 || $pageSize < 1 || count($items) > $pageSize) {
            throw new \InvalidArgumentException('Invalid page.');
        }
        $this->pageCount = self::pageCountFor($total, $pageSize);
        if ($page > $this->pageCount) {
            throw new \InvalidArgumentException('Page exceeds page count.');
        }
    }

    public static function pageCountFor(int $total, int $pageSize): int
    {
        return max(1, intdiv($total, $pageSize) + (0 === $total % $pageSize ? 0 : 1));
    }
}
