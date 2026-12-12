<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Maintenance;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** @internal One run shares its time budget across all tables. */
final class RetentionBatch
{
    private readonly float $started;
    private int $batches = 0;
    private int $affected = 0;
    private bool $timedOut = false;

    public function __construct(
        private readonly int $size = 250,
        private readonly int $seconds = 0,
        private readonly bool $singlePass = false,
    ) {
        if ($size < 1 || $size > 500 || $seconds < 0 || $seconds > 3600) {
            throw new \InvalidArgumentException('Invalid retention batch size or time budget.');
        }
        $this->started = hrtime(true) / 1e9;
    }

    /**
     * Only internal SQL literals are accepted. Each write commits independently.
     *
     * @param literal-string      $table
     * @param literal-string      $key
     * @param literal-string      $predicate
     * @param list<int|string>    $parameters
     * @param literal-string|null $assignments
     */
    public function apply(Connection $connection, string $table, string $key, string $predicate, array $parameters, ?string $assignments = null): int
    {
        if ($connection->isTransactionActive()) {
            throw new \LogicException('Retention requires an independent committed connection.');
        }
        $changed = 0;
        $cursor = null;
        $write = null === $assignments ? 'DELETE FROM '.$table : 'UPDATE '.$table.' SET '.$assignments;
        do {
            if ($this->seconds > 0 && $this->elapsed() >= $this->seconds) {
                $this->timedOut = true;
                break;
            }
            $query = $connection->createQueryBuilder()->select($key)->from($table)
                ->where($predicate)->orderBy($key, 'ASC')->setMaxResults($this->size);
            $values = $parameters;
            if (null !== $cursor) {
                $query->andWhere($key.' > ?');
                $values[] = $cursor;
            }
            $ids = $query->setParameters($values)->executeQuery()->fetchFirstColumn();
            if ([] === $ids) {
                break;
            }
            $cursor = $ids[array_key_last($ids)];
            // Recheck source and eligibility in the write. A refreshed row may no longer qualify.
            $count = (int) $connection->executeStatement(
                $write.' WHERE ('.$predicate.') AND '.$key.' IN (?)',
                [...$parameters, $ids],
                [count($parameters) => ArrayParameterType::STRING],
            );
            $changed += $count;
            $this->affected += $count;
            ++$this->batches;
        } while (!$this->singlePass && count($ids) === $this->size);

        return $changed;
    }

    public function timedOut(): bool
    {
        return $this->timedOut;
    }

    public function summary(): string
    {
        return sprintf('%d rows affected in %d batches (%.3f s).', $this->affected, $this->batches, $this->elapsed());
    }

    private function elapsed(): float
    {
        return hrtime(true) / 1e9 - $this->started;
    }
}
