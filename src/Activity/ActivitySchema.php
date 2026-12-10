<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Activity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Table;

final readonly class ActivitySchema
{
    public const string PRESENCE = 'novora_uc_presence';
    public const string EVENTS = 'novora_uc_activity';

    public function __construct(private Connection $connection)
    {
    }

    /** @return list<Table> */
    public function tables(): array
    {
        $presence = new Table(self::PRESENCE);
        $presence->addColumn('source', 'string', ['length' => 64]);
        $presence->addColumn('subject_key', 'string', ['length' => 64]);
        $presence->addColumn('last_seen', 'bigint');
        $presence->setPrimaryKey(['source', 'subject_key']);
        $presence->addIndex(['source', 'last_seen'], 'novora_uc_presence_age');

        $events = new Table(self::EVENTS);
        $events->addColumn('event_id', 'string', ['length' => 32]);
        $events->addColumn('source', 'string', ['length' => 64]);
        $events->addColumn('subject_key', 'string', ['length' => 64]);
        $events->addColumn('event_type', 'string', ['length' => 40]);
        $events->addColumn('occurred_at', 'bigint');
        $events->addColumn('actor_key', 'string', ['length' => 64, 'notnull' => false]);
        $events->addColumn('actor_id', 'string', ['length' => 256, 'notnull' => false]);
        $events->setPrimaryKey(['event_id']);
        $events->addIndex(['source', 'subject_key', 'occurred_at'], 'novora_uc_event_subject');
        $events->addIndex(['source', 'occurred_at'], 'novora_uc_event_age');
        $events->addIndex(['source', 'actor_key'], 'novora_uc_event_actor');

        return [$presence, $events];
    }

    /** Create only missing tables; never change existing schemas automatically. */
    public function install(): void
    {
        $manager = $this->connection->createSchemaManager();
        foreach ($this->tables() as $table) {
            if (!$manager->tablesExist([$table->getName()])) {
                $manager->createTable($table);
            }
        }
    }
}
