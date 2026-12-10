<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Table;

final readonly class RiskSchema
{
    public const string EVENTS = 'novora_uc_risk_events';
    public const string ALERTS = 'novora_uc_risk_alerts';

    public function __construct(private Connection $connection)
    {
    }

    /** @return list<Table> */
    public function tables(): array
    {
        $events = new Table(self::EVENTS);
        $events->addColumn('event_id', 'string', ['length' => 32]);
        $events->addColumn('source', 'string', ['length' => 64]);
        $events->addColumn('event_type', 'string', ['length' => 32]);
        $events->addColumn('occurred_at', 'bigint');
        foreach (['subject_key', 'target_key', 'client_key', 'client_profile'] as $name) {
            $events->addColumn($name, 'string', ['length' => 64, 'notnull' => false]);
        }
        $events->addColumn('country', 'string', ['length' => 2, 'notnull' => false]);
        foreach (['latitude', 'longitude', 'accuracy_km'] as $name) {
            $events->addColumn($name, 'float', ['notnull' => false]);
        }
        $events->setPrimaryKey(['event_id']);
        $events->addIndex(['source', 'event_type', 'client_key', 'occurred_at'], 'novora_risk_client');
        $events->addIndex(['source', 'event_type', 'target_key', 'occurred_at'], 'novora_risk_target');
        $events->addIndex(['source', 'subject_key', 'event_type', 'occurred_at'], 'novora_risk_subject');
        $events->addIndex(['source', 'occurred_at'], 'novora_risk_age');

        $alerts = new Table(self::ALERTS);
        $alerts->addColumn('alert_id', 'string', ['length' => 64]);
        $alerts->addColumn('source', 'string', ['length' => 64]);
        $alerts->addColumn('detector', 'string', ['length' => 64]);
        $alerts->addColumn('score', 'smallint');
        $alerts->addColumn('subject_key', 'string', ['length' => 64, 'notnull' => false]);
        $alerts->addColumn('scope_key', 'string', ['length' => 64]);
        $alerts->addColumn('occurred_at', 'bigint');
        $alerts->addColumn('observed_value', 'bigint', ['notnull' => false]);
        $alerts->addColumn('threshold_value', 'bigint', ['notnull' => false]);
        $alerts->addColumn('country', 'string', ['length' => 2, 'notnull' => false]);
        $alerts->addColumn('previous_country', 'string', ['length' => 2, 'notnull' => false]);
        $alerts->setPrimaryKey(['alert_id']);
        $alerts->addIndex(['source', 'occurred_at'], 'novora_risk_alert_age');
        $alerts->addIndex(['source', 'subject_key', 'occurred_at'], 'novora_risk_alert_subject');

        return [$events, $alerts];
    }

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
