<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Activity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Novora\UserCenterBundle\Maintenance\RetentionBatch;

final readonly class ActivityStore
{
    public function __construct(
        private Connection $connection,
        private ActivityConfiguration $configuration,
    ) {
    }

    public function touch(string $id, int $now): void
    {
        $this->requireIndependentWrite();
        $key = ActivityIdentity::key($id);
        $parameters = [$this->configuration->source, $key];
        $lastSeen = $this->connection->fetchOne(
            'SELECT last_seen FROM '.ActivitySchema::PRESENCE.' WHERE source = ? AND subject_key = ?',
            $parameters,
        );
        if (false === $lastSeen) {
            try {
                $this->connection->insert(ActivitySchema::PRESENCE, [
                    'source' => $this->configuration->source,
                    'subject_key' => $key,
                    'last_seen' => $now,
                ]);

                return;
            } catch (UniqueConstraintViolationException) {
                // A concurrent first request inserted the row. The conditional
                // update below preserves monotonicity and the write interval.
            }
        } elseif ((int) $lastSeen > $now - $this->configuration->writeInterval) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE '.ActivitySchema::PRESENCE.' SET last_seen = ? WHERE source = ? AND subject_key = ? AND last_seen <= ?',
            [$now, ...$parameters, $now - $this->configuration->writeInterval],
        );
    }

    public function record(string $id, ActivityType $type, int $now, ?string $actorId = null): void
    {
        $this->requireIndependentWrite();
        $this->connection->insert(ActivitySchema::EVENTS, [
            'event_id' => bin2hex(random_bytes(16)),
            'source' => $this->configuration->source,
            'subject_key' => ActivityIdentity::key($id),
            'event_type' => $type->value,
            'occurred_at' => $now,
            'actor_key' => null === $actorId ? null : ActivityIdentity::key($actorId),
            'actor_id' => $actorId,
        ]);
    }

    /**
     * One batch query for the current directory page, not one query per row.
     *
     * @param list<string> $ids
     *
     * @return array<string, int> keyed by the canonical subject key
     */
    public function lastSeen(array $ids, int $now): array
    {
        if ([] === $ids) {
            return [];
        }
        if (count($ids) > 100) {
            throw new \InvalidArgumentException('Presence batches are limited to 100 directory records.');
        }
        $keys = array_map(ActivityIdentity::key(...), $ids);
        $rows = $this->connection->executeQuery(
            'SELECT subject_key, last_seen FROM '.ActivitySchema::PRESENCE.' WHERE source = ? AND subject_key IN (?) AND last_seen >= ? AND last_seen <= ?',
            [$this->configuration->source, $keys, $this->configuration->cutoff($now), $now],
            [\Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER],
        )->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['subject_key']] = (int) $row['last_seen'];
        }

        return $result;
    }

    /** @return list<array{type: string, occurred_at: int, actor_id: ?string}> */
    public function history(string $id, int $now): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('event_type', 'occurred_at', 'actor_id')
            ->from(ActivitySchema::EVENTS)
            ->where('source = :source AND subject_key = :subject AND occurred_at >= :cutoff AND occurred_at <= :now')
            ->setParameter('now', $now)
            ->setParameter('source', $this->configuration->source)
            ->setParameter('subject', ActivityIdentity::key($id))
            ->setParameter('cutoff', $this->configuration->cutoff($now))
            ->orderBy('occurred_at', 'DESC')
            ->addOrderBy('event_id', 'DESC')
            ->setMaxResults($this->configuration->historyLimit)
            ->executeQuery()
            ->fetchAllAssociative();
        $events = [];
        foreach ($rows as $row) {
            $events[] = [
                'type' => (string) $row['event_type'],
                'occurred_at' => (int) $row['occurred_at'],
                'actor_id' => null === $row['actor_id'] ? null : (string) $row['actor_id'],
            ];
        }

        return $events;
    }

    /** @return array{last_changed: ?int, reset_requests: int, reset_issued: int, reset_completed: int} */
    public function passwordSummary(string $id, int $now): array
    {
        $summary = ['last_changed' => null, 'reset_requests' => 0, 'reset_issued' => 0, 'reset_completed' => 0];
        $types = [
            ActivityType::PasswordChanged->value,
            ActivityType::PasswordAdminChanged->value,
            ActivityType::PasswordResetRequested->value,
            ActivityType::PasswordResetIssued->value,
            ActivityType::PasswordResetCompleted->value,
        ];
        $rows = $this->connection->executeQuery(
            'SELECT event_type, COUNT(*) AS event_count, MAX(occurred_at) AS latest FROM '.ActivitySchema::EVENTS.' WHERE source = ? AND subject_key = ? AND occurred_at >= ? AND occurred_at <= ? AND event_type IN (?) GROUP BY event_type',
            [$this->configuration->source, ActivityIdentity::key($id), $this->configuration->cutoff($now), $now, $types],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::STRING],
        )->fetchAllAssociative();
        foreach ($rows as $row) {
            $type = ActivityType::tryFrom((string) $row['event_type']);
            if (in_array($type, [ActivityType::PasswordChanged, ActivityType::PasswordAdminChanged, ActivityType::PasswordResetCompleted], true)) {
                $latest = (int) $row['latest'];
                $summary['last_changed'] = max($summary['last_changed'] ?? $latest, $latest);
            }
            switch ($type) {
                case ActivityType::PasswordResetRequested:
                    $summary['reset_requests'] = (int) $row['event_count'];
                    break;
                case ActivityType::PasswordResetIssued:
                    $summary['reset_issued'] = (int) $row['event_count'];
                    break;
                case ActivityType::PasswordResetCompleted:
                    $summary['reset_completed'] = (int) $row['event_count'];
                    break;
            }
        }

        return $summary;
    }

    /**
     * Source-scoped, bounded read model. Authorization belongs to the caller.
     *
     * @return array{since: int, online: int, counts: array<string, int>, recent: list<array{type: string, occurred_at: int}>}
     */
    public function overview(int $now, int $since, int $limit, ?string $subjectId = null): array
    {
        $this->requireIndependentWrite();
        if ($limit < 1 || $limit > 100 || $since > $now) {
            throw new \InvalidArgumentException('Invalid activity overview bounds.');
        }
        $since = max($since, $this->configuration->cutoff($now));
        $query = $this->connection->createQueryBuilder()
            ->from(ActivitySchema::EVENTS)
            ->where('source = :source AND occurred_at >= :since AND occurred_at <= :now')
            ->setParameter('source', $this->configuration->source)
            ->setParameter('since', $since)
            ->setParameter('now', $now);
        $presence = $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(ActivitySchema::PRESENCE)
            ->where('source = :source AND last_seen >= :cutoff AND last_seen <= :now')
            ->setParameter('source', $this->configuration->source)
            ->setParameter('cutoff', $now - $this->configuration->onlineWindow)
            ->setParameter('now', $now);
        if (null !== $subjectId) {
            $key = ActivityIdentity::key($subjectId);
            $query->andWhere('subject_key = :subject')->setParameter('subject', $key);
            $presence->andWhere('subject_key = :subject')->setParameter('subject', $key);
        }

        $counts = [];
        foreach ((clone $query)->select('event_type', 'COUNT(*) AS event_count')->groupBy('event_type')->executeQuery()->fetchAllAssociative() as $row) {
            $counts[(string) $row['event_type']] = (int) $row['event_count'];
        }
        $recent = [];
        foreach ($query->select('event_type', 'occurred_at')->orderBy('occurred_at', 'DESC')->addOrderBy('event_id', 'DESC')->setMaxResults($limit)->executeQuery()->fetchAllAssociative() as $row) {
            $recent[] = ['type' => (string) $row['event_type'], 'occurred_at' => (int) $row['occurred_at']];
        }

        return [
            'since' => $since,
            'online' => (int) $presence->executeQuery()->fetchOne(),
            'counts' => $counts,
            'recent' => $recent,
        ];
    }

    public function purge(int $now, ?RetentionBatch $batch = null): int
    {
        $this->requireIndependentWrite();
        $batch ??= new RetentionBatch();
        $parameters = [$this->configuration->source, $this->configuration->cutoff($now)];

        return $batch->apply($this->connection, ActivitySchema::EVENTS, 'event_id', 'source = ? AND occurred_at < ?', $parameters)
            + $batch->apply($this->connection, ActivitySchema::PRESENCE, 'subject_key', 'source = ? AND last_seen < ?', $parameters);
    }

    /** Delete records about the identity, including actor references in other histories. */
    public function forget(string $id): int
    {
        $this->requireIndependentWrite();
        $key = ActivityIdentity::key($id);
        $source = $this->configuration->source;

        return $this->connection->transactional(fn (): int => $this->connection->executeStatement(
            'DELETE FROM '.ActivitySchema::EVENTS.' WHERE source = ? AND (subject_key = ? OR actor_key = ?)',
            [$source, $key, $key],
        ) + $this->connection->executeStatement(
            'DELETE FROM '.ActivitySchema::PRESENCE.' WHERE source = ? AND subject_key = ?',
            [$source, $key],
        ));
    }

    private function requireIndependentWrite(): void
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Activity writes must not join an application transaction. Configure a separate connection if necessary.');
        }
    }
}
