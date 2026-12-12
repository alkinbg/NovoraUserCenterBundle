<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Novora\UserCenterBundle\Maintenance\RetentionBatch;

final readonly class SessionStore
{
    public function __construct(
        private Connection $connection,
        private SessionConfiguration $configuration,
    ) {
    }

    public function register(string $id, SessionClient $client, int $now): SessionRecord
    {
        $this->requireIndependentConnection();
        $record = new SessionRecord(
            bin2hex(random_bytes(16)),
            ActivityIdentity::key($id),
            $client,
            $now,
            $now,
            $now + $this->configuration->maximumLifetime,
        );
        $this->connection->insert(SessionSchema::TABLE, [
            'session_ref' => $record->reference,
            'source' => $this->configuration->source,
            'subject_key' => $record->subjectKey,
            'browser' => $client->browser,
            'platform' => $client->platform,
            'device' => $client->device,
            'created_at' => $record->createdAt,
            'last_seen' => $record->lastSeen,
            'expires_at' => $record->expiresAt,
        ]);

        return $record;
    }

    public function findActive(string $reference, int $now): ?SessionRecord
    {
        $this->requireIndependentConnection();
        if (!SessionRecord::validReference($reference)) {
            return null;
        }
        $row = $this->active($now)->andWhere('session_ref = :reference')
            ->setParameter('reference', $reference)
            ->executeQuery()->fetchAssociative();

        return false === $row ? null : $this->record($row);
    }

    /** @return list<SessionRecord> */
    public function forSubject(string $id, int $now): array
    {
        $this->requireIndependentConnection();
        $rows = $this->active($now)->andWhere('subject_key = :subject')
            ->setParameter('subject', ActivityIdentity::key($id))
            ->orderBy('last_seen', 'DESC')
            ->addOrderBy('session_ref', 'DESC')
            ->setMaxResults($this->configuration->listLimit)
            ->executeQuery()->fetchAllAssociative();

        return array_map($this->record(...), $rows);
    }

    /**
     * Count potentially usable registered sessions, not currently connected people.
     *
     * @return array{sessions: int, subjects: int}
     */
    public function overview(int $now, ?string $subjectId = null): array
    {
        $this->requireIndependentConnection();
        $query = $this->active($now)
            ->select('COUNT(*) AS session_count', 'COUNT(DISTINCT subject_key) AS subject_count')
            ->andWhere('created_at <= :now AND last_seen <= :now');
        if (null !== $subjectId) {
            $query->andWhere('subject_key = :subject')->setParameter('subject', ActivityIdentity::key($subjectId));
        }
        $row = $query->executeQuery()->fetchAssociative();
        if (false === $row) {
            throw new \RuntimeException('Session summary unavailable.');
        }

        return ['sessions' => (int) $row['session_count'], 'subjects' => (int) $row['subject_count']];
    }

    public function touch(SessionRecord $record, int $now): void
    {
        $this->requireIndependentConnection();
        if ($record->lastSeen > $now - $this->configuration->writeInterval) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE '.SessionSchema::TABLE.' SET last_seen = ? WHERE source = ? AND session_ref = ? AND subject_key = ? AND revoked_at IS NULL AND expires_at > ? AND last_seen > ? AND last_seen <= ?',
            [$now, $this->configuration->source, $record->reference, $record->subjectKey, $now, $now - $this->configuration->idleTimeout, $now - $this->configuration->writeInterval],
        );
    }

    /** End a session identified by a server-side marker, not a submitted ID. */
    public function end(string $reference, int $now): void
    {
        $this->requireIndependentConnection();
        if (!SessionRecord::validReference($reference)) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE '.SessionSchema::TABLE.' SET revoked_at = ? WHERE source = ? AND session_ref = ? AND revoked_at IS NULL',
            [$now, $this->configuration->source, $reference],
        );
    }

    public function revoke(string $id, string $reference, string $current, int $now): int
    {
        $this->requireIndependentConnection();
        if (!SessionRecord::validReference($reference) || $reference === $current) {
            throw new \InvalidArgumentException('Select a different managed session.');
        }

        return (int) $this->connection->executeStatement(
            'UPDATE '.SessionSchema::TABLE.' SET revoked_at = ? WHERE source = ? AND subject_key = ? AND session_ref = ? AND revoked_at IS NULL AND expires_at > ? AND last_seen > ?',
            [$now, $this->configuration->source, ActivityIdentity::key($id), $reference, $now, $now - $this->configuration->idleTimeout],
        );
    }

    public function revokeOthers(string $id, string $current, int $now): int
    {
        $this->requireIndependentConnection();
        if (!SessionRecord::validReference($current)) {
            throw new \InvalidArgumentException('A current managed session is required.');
        }

        return (int) $this->connection->executeStatement(
            'UPDATE '.SessionSchema::TABLE.' SET revoked_at = ? WHERE source = ? AND subject_key = ? AND session_ref <> ? AND revoked_at IS NULL AND expires_at > ? AND last_seen > ?',
            [$now, $this->configuration->source, ActivityIdentity::key($id), $current, $now, $now - $this->configuration->idleTimeout],
        );
    }

    /** Missing rows always deny access; purging a revoked row cannot resurrect it. */
    public function purge(int $now, ?RetentionBatch $batch = null): int
    {
        $this->requireIndependentConnection();
        $batch ??= new RetentionBatch();

        return $batch->apply(
            $this->connection, SessionSchema::TABLE, 'session_ref',
            'source = ? AND (revoked_at IS NOT NULL OR expires_at <= ? OR last_seen <= ?)',
            [$this->configuration->source, $now, $now - $this->configuration->idleTimeout],
        );
    }

    /** Host hook for account deletion or credential changes; also removes client labels. */
    public function forget(string $id): int
    {
        $this->requireIndependentConnection();

        return (int) $this->connection->delete(SessionSchema::TABLE, [
            'source' => $this->configuration->source,
            'subject_key' => ActivityIdentity::key($id),
        ]);
    }

    private function active(int $now): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('session_ref', 'subject_key', 'browser', 'platform', 'device', 'created_at', 'last_seen', 'expires_at')
            ->from(SessionSchema::TABLE)
            ->where('source = :source AND revoked_at IS NULL AND expires_at > :now AND last_seen > :cutoff')
            ->setParameter('source', $this->configuration->source)
            ->setParameter('now', $now)
            ->setParameter('cutoff', $now - $this->configuration->idleTimeout);
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): SessionRecord
    {
        return new SessionRecord(
            (string) $row['session_ref'],
            (string) $row['subject_key'],
            new SessionClient((string) $row['browser'], (string) $row['platform'], (string) $row['device']),
            (int) $row['created_at'],
            (int) $row['last_seen'],
            (int) $row['expires_at'],
        );
    }

    private function requireIndependentConnection(): void
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('The security session registry requires an independent committed connection.');
        }
    }
}
