<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Table;

final readonly class SessionSchema
{
    public const string TABLE = 'novora_uc_sessions';

    public function __construct(private Connection $connection)
    {
    }

    public function table(): Table
    {
        $table = new Table(self::TABLE);
        $table->addColumn('session_ref', 'string', ['length' => 32]);
        $table->addColumn('source', 'string', ['length' => 64]);
        $table->addColumn('subject_key', 'string', ['length' => 64]);
        $table->addColumn('browser', 'string', ['length' => 16]);
        $table->addColumn('platform', 'string', ['length' => 16]);
        $table->addColumn('device', 'string', ['length' => 16]);
        $table->addColumn('created_at', 'bigint');
        $table->addColumn('last_seen', 'bigint');
        $table->addColumn('expires_at', 'bigint');
        $table->addColumn('revoked_at', 'bigint', ['notnull' => false]);
        $table->setPrimaryKey(['session_ref']);
        $table->addIndex(['source', 'subject_key', 'revoked_at', 'last_seen'], 'novora_uc_session_subject');
        $table->addIndex(['source', 'expires_at'], 'novora_uc_session_expiry');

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
