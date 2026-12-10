<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
use Novora\UserCenterBundle\Activity\ActivityIdentity;

final readonly class RiskStore implements RiskHistoryInterface
{
    public function __construct(
        private Connection $connection,
        private RiskConfiguration $configuration,
    ) {
    }

    public function record(RiskObservation $event): void
    {
        $this->requireIndependentConnection();
        $this->connection->insert(RiskSchema::EVENTS, [
            'event_id' => bin2hex(random_bytes(16)),
            'source' => $this->configuration->source,
            'event_type' => $event->type->value,
            'occurred_at' => $event->occurredAt,
            'subject_key' => $event->subjectKey,
            'target_key' => $event->targetKey,
            'client_key' => $event->clientKey,
            'client_profile' => $event->clientProfile,
            'country' => $event->location?->country,
            'latitude' => $event->location?->latitude,
            'longitude' => $event->location?->longitude,
            'accuracy_km' => $event->location?->accuracyKm,
        ]);
    }

    public function alert(RiskFinding $finding, int $now): bool
    {
        $this->requireIndependentConnection();
        $bucket = intdiv($now, $finding->deduplicationWindow);
        $id = hash('sha256', $this->configuration->source."\0".$finding->code."\0".$finding->scopeKey."\0".$finding->deduplicationWindow."\0".$bucket);

        try {
            $this->connection->insert(RiskSchema::ALERTS, [
                'alert_id' => $id,
                'source' => $this->configuration->source,
                'detector' => $finding->code,
                'score' => $finding->score,
                'subject_key' => $finding->subjectKey,
                'scope_key' => $finding->scopeKey,
                'occurred_at' => $now,
                'observed_value' => $finding->observed,
                'threshold_value' => $finding->threshold,
                'country' => $finding->country,
                'previous_country' => $finding->previousCountry,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The source/rule/scope/time-bucket alert was already recorded.
            return false;
        }

        return true;
    }

    public function count(RiskEventType $type, RiskScope $scope, string $key, int $since, int $until): int
    {
        return (int) $this->events($type, $since, $until)->select('COUNT(*)')
            ->andWhere($scope->value.' = :key')
            ->setParameter('key', $key)
            ->executeQuery()->fetchOne();
    }

    public function distinctTargets(string $clientKey, int $since, int $until, ?string $excluding = null): int
    {
        $query = $this->events(RiskEventType::LoginFailed, $since, $until)
            ->select('COUNT(DISTINCT target_key)')
            ->andWhere('client_key = :client AND target_key IS NOT NULL')
            ->setParameter('client', $clientKey);
        if (null !== $excluding) {
            $query->andWhere('target_key <> :excluded')->setParameter('excluded', $excluding);
        }

        return (int) $query->executeQuery()->fetchOne();
    }

    public function hasContext(string $subjectKey, RiskContext $context, ?string $value, int $since, int $until): bool
    {
        $query = $this->events(RiskEventType::LoginSucceeded, $since, $until)
            ->select('event_id')
            ->andWhere('subject_key = :subject')
            ->setParameter('subject', $subjectKey)
            ->setMaxResults(1);
        if (null === $value) {
            $query->andWhere($context->value.' IS NOT NULL');
        } else {
            $query->andWhere($context->value.' = :context')->setParameter('context', $value);
        }

        return false !== $query->executeQuery()->fetchOne();
    }

    public function lastLogin(string $subjectKey, int $since, int $until): ?RiskObservation
    {
        $row = $this->events(RiskEventType::LoginSucceeded, $since, $until)
            ->select('occurred_at', 'client_key', 'client_profile', 'country', 'latitude', 'longitude', 'accuracy_km')
            ->andWhere('subject_key = :subject')
            ->setParameter('subject', $subjectKey)
            ->orderBy('occurred_at', 'DESC')
            ->addOrderBy('event_id', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()->fetchAssociative();
        if (false === $row) {
            return null;
        }
        $location = null === $row['country'] ? null : new RiskLocation(
            (string) $row['country'],
            null === $row['latitude'] ? null : (float) $row['latitude'],
            null === $row['longitude'] ? null : (float) $row['longitude'],
            null === $row['accuracy_km'] ? null : (float) $row['accuracy_km'],
        );

        return new RiskObservation(
            RiskEventType::LoginSucceeded,
            (int) $row['occurred_at'],
            $subjectKey,
            clientKey: null === $row['client_key'] ? null : (string) $row['client_key'],
            clientProfile: null === $row['client_profile'] ? null : (string) $row['client_profile'],
            location: $location,
        );
    }

    /**
     * Bounded, retention-scoped read model for a host-authorized security center.
     * An absent subject filter includes aggregate/network signals, not only known accounts.
     *
     * @return list<array{id: string, detector: string, score: int, subject_key: ?string, occurred_at: int, observed: ?int, threshold: ?int, country: ?string, previous_country: ?string}>
     */
    public function recentAlerts(int $now, int $limit = 50, ?string $subjectId = null): array
    {
        $this->requireIndependentConnection();
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Alert reads are limited to 100 records.');
        }
        $query = $this->connection->createQueryBuilder()
            ->select('alert_id', 'detector', 'score', 'subject_key', 'occurred_at', 'observed_value', 'threshold_value', 'country', 'previous_country')
            ->from(RiskSchema::ALERTS)
            ->where('source = :source AND occurred_at >= :cutoff AND occurred_at <= :now')
            ->setParameter('source', $this->configuration->source)
            ->setParameter('cutoff', $this->configuration->cutoff($now))
            ->setParameter('now', $now)
            ->orderBy('occurred_at', 'DESC')
            ->addOrderBy('alert_id', 'DESC')
            ->setMaxResults($limit);
        if (null !== $subjectId) {
            $query->andWhere('subject_key = :subject')->setParameter('subject', ActivityIdentity::key($subjectId));
        }
        $result = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $result[] = [
                'id' => (string) $row['alert_id'],
                'detector' => (string) $row['detector'],
                'score' => (int) $row['score'],
                'subject_key' => null === $row['subject_key'] ? null : (string) $row['subject_key'],
                'occurred_at' => (int) $row['occurred_at'],
                'observed' => null === $row['observed_value'] ? null : (int) $row['observed_value'],
                'threshold' => null === $row['threshold_value'] ? null : (int) $row['threshold_value'],
                'country' => null === $row['country'] ? null : (string) $row['country'],
                'previous_country' => null === $row['previous_country'] ? null : (string) $row['previous_country'],
            ];
        }

        return $result;
    }

    public function purge(int $now): int
    {
        $this->requireIndependentConnection();
        $parameters = [$this->configuration->source, $this->configuration->cutoff($now)];

        return $this->connection->transactional(fn (): int => (int) $this->connection->executeStatement(
            'DELETE FROM '.RiskSchema::EVENTS.' WHERE source = ? AND occurred_at < ?',
            $parameters,
        ) + (int) $this->connection->executeStatement(
            'DELETE FROM '.RiskSchema::ALERTS.' WHERE source = ? AND occurred_at < ?',
            $parameters,
        ));
    }

    public function forget(string $id): int
    {
        $this->requireIndependentConnection();
        $criteria = ['source' => $this->configuration->source, 'subject_key' => ActivityIdentity::key($id)];

        return $this->connection->transactional(fn (): int => (int) $this->connection->delete(RiskSchema::EVENTS, $criteria)
            + (int) $this->connection->delete(RiskSchema::ALERTS, $criteria));
    }

    private function events(RiskEventType $type, int $since, int $until): QueryBuilder
    {
        $this->requireIndependentConnection();

        return $this->connection->createQueryBuilder()
            ->from(RiskSchema::EVENTS)
            ->where('source = :source AND event_type = :type AND occurred_at >= :since AND occurred_at <= :until')
            ->setParameter('source', $this->configuration->source)
            ->setParameter('type', $type->value)
            ->setParameter('since', max($since, $this->configuration->cutoff($until)))
            ->setParameter('until', $until);
    }

    private function requireIndependentConnection(): void
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Risk monitoring requires an independent committed connection.');
        }
    }
}
