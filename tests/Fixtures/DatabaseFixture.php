<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * Test-only connection to in-memory SQLite or a disposable CI service.
 * No host DSN, credentials or database name can be supplied through the environment.
 */
final readonly class DatabaseFixture
{
    public Connection $connection;
    public string $engine;

    /** @param list<string> $tables exact fixture-owned table names, in drop order */
    public function __construct(private array $tables, ?Configuration $configuration = null)
    {
        $this->engine = getenv('NOVORA_TEST_DATABASE') ?: 'sqlite';
        $connection = self::connect($this->engine, $configuration);
        try {
            if ([] !== $connection->createSchemaManager()->listTableNames()) {
                throw new \LogicException('Database fixture requires an empty disposable database.');
            }
        } catch (\Throwable $exception) {
            $connection->close();

            throw $exception;
        }

        $this->connection = $connection;
    }

    /** A second connection to the same disposable server database. */
    public function peer(): Connection
    {
        if ('sqlite' === $this->engine) {
            throw new \LogicException('In-memory SQLite does not share state between connections.');
        }

        return self::connect($this->engine);
    }

    public function close(): void
    {
        try {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if ('sqlite' !== $this->engine) {
                $manager = $this->connection->createSchemaManager();
                $actual = $manager->listTableNames();
                if ([] !== array_diff($actual, $this->tables)) {
                    throw new \LogicException('Refusing to clean up unexpected tables in the database fixture.');
                }
                foreach ($this->tables as $table) {
                    if (in_array($table, $actual, true)) {
                        $manager->dropTable($table);
                    }
                }
            }
        } finally {
            $this->connection->close();
        }
    }

    /** Open an independent connection using only the fixed fixture credentials. */
    public static function connect(string $engine, ?Configuration $configuration = null): Connection
    {
        if ('sqlite' === $engine) {
            return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        }
        if ('1' !== getenv('NOVORA_DISPOSABLE_DATABASE') || !in_array($engine, ['mysql', 'mariadb', 'postgres'], true)) {
            throw new \LogicException('Explicit disposable database opt-in and a supported fixture engine are required.');
        }

        return DriverManager::getConnection([
            'driver' => 'postgres' === $engine ? 'pdo_pgsql' : 'pdo_mysql',
            'host' => '127.0.0.1',
            'port' => 'postgres' === $engine ? 5432 : 3306,
            'dbname' => 'novora_compatibility_test',
            'user' => 'novora_fixture',
            'password' => 'fixture-only-password',
            'charset' => 'postgres' === $engine ? 'UTF8' : 'utf8mb4',
        ], $configuration);
    }
}
