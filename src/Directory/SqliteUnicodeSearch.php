<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\SqlOutputWalker;
use Pdo\Sqlite;

/** @internal */
final class SqliteUnicodeSearch
{
    public const string FUNCTION_NAME = 'novora_uc_unicode_fold';

    public static function prepare(Connection $connection): bool
    {
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return false;
        }
        if (!extension_loaded('mbstring')) {
            throw new \LogicException('Unicode directory search on SQLite requires ext-mbstring or a custom directory adapter.');
        }

        $native = $connection->getNativeConnection();
        $fold = static fn (?string $value): ?string => null === $value ? null : mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
        // Reserve a bundle-specific function on this connection only. Never
        // replace the host's built-in LOWER, LIKE or collation.
        $registered = match (true) {
            $native instanceof Sqlite => $native->createFunction(self::FUNCTION_NAME, $fold, 1),
            $native instanceof \PDO => $native->sqliteCreateFunction(self::FUNCTION_NAME, $fold, 1),
            $native instanceof \SQLite3 => $native->createFunction(self::FUNCTION_NAME, $fold, 1),
            default => false,
        };
        if (!$registered) {
            throw new \LogicException('Unable to register the Novora SQLite Unicode search function; configure a custom directory adapter.');
        }

        return true;
    }

    public static function apply(Query $query): void
    {
        $walker = $query->getHint(Query::HINT_CUSTOM_OUTPUT_WALKER);
        if (false !== $walker && null !== $walker && SqlOutputWalker::class !== $walker) {
            throw new \LogicException('A custom Doctrine output walker is configured; use a custom directory adapter for SQLite Unicode search.');
        }

        $query->setHint(Query::HINT_CUSTOM_OUTPUT_WALKER, SqliteUnicodeSearchWalker::class);
    }
}
