<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Table;

final readonly class RecoveryOutboxSchema
{
    public const string TABLE = 'novora_uc_recovery_outbox';

    public function __construct(private Connection $connection)
    {
    }

    public function table(): Table
    {
        $table = new Table(self::TABLE);
        $table->addColumn('source', 'string', ['length' => 64]);
        $table->addColumn('request_id', 'string', ['length' => 32]);
        $table->addColumn('payload', 'text', ['notnull' => false]);
        $table->addColumn('expires_at', 'bigint');
        $table->addColumn('receipt_until', 'bigint');
        $table->addColumn('available_at', 'bigint');
        $table->addColumn('attempts', 'integer');
        $table->addColumn('lease_until', 'bigint');
        $table->addColumn('lease_token', 'string', ['length' => 32, 'notnull' => false]);
        $table->setPrimaryKey(['source', 'request_id']);
        $table->addIndex(['source', 'available_at', 'lease_until'], 'novora_uc_recovery_due');
        $table->addIndex(['source', 'receipt_until'], 'novora_uc_recovery_receipt');

        return $table;
    }

    /** Create only the missing table. Production hosts should review a migration. */
    public function install(): void
    {
        $manager = $this->connection->createSchemaManager();
        if (!$manager->tablesExist([self::TABLE])) {
            $manager->createTable($this->table());
        }
    }
}
