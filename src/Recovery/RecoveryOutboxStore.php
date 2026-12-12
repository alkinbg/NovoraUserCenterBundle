<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Doctrine\DBAL\Connection;
use Novora\UserCenterBundle\Maintenance\RetentionBatch;

final readonly class RecoveryOutboxStore implements RecoveryOutboxWriterInterface
{
    public const int MAX_ATTEMPTS = 6;
    public const int LEASE_SECONDS = 300;

    public function __construct(
        private Connection $connection,
        private RecoveryDeliveryCipher $cipher,
        private string $source,
    ) {
        if (!preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $source)) {
            throw new \InvalidArgumentException('Invalid recovery outbox source.');
        }
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function hasReceipt(string $requestId): bool
    {
        $this->requireIssuanceTransaction();

        return false !== $this->connection->fetchOne(
            'SELECT request_id FROM '.RecoveryOutboxSchema::TABLE.' WHERE source = ? AND request_id = ?',
            [$this->source, $requestId],
        );
    }

    public function record(string $requestId, #[\SensitiveParameter] ?RecoveryDelivery $delivery, int $receiptUntil, int $now): void
    {
        $this->requireIssuanceTransaction();
        if (!preg_match('/\A[a-f0-9]{32}\z/', $requestId) || $receiptUntil <= $now) {
            throw new \InvalidArgumentException('Invalid recovery outbox receipt.');
        }
        $expires = $delivery?->token->getExpiresAt()->getTimestamp() ?? $now;
        $this->connection->insert(RecoveryOutboxSchema::TABLE, [
            'source' => $this->source,
            'request_id' => $requestId,
            'payload' => null === $delivery ? null : $this->cipher->seal($requestId, $delivery),
            'expires_at' => $expires,
            'receipt_until' => max($receiptUntil, $expires),
            'available_at' => $now,
            'attempts' => 0,
            'lease_until' => 0,
            'lease_token' => null,
        ]);
    }

    public function claim(int $now): ?RecoveryOutboxClaim
    {
        return $this->tryClaim($now) ?: null;
    }

    /** @internal Null means no due row, false means another worker won every race. */
    public function tryClaim(int $now): RecoveryOutboxClaim|false|null
    {
        $this->requireCommittedConnection();
        $due = 'source = :source AND payload IS NOT NULL AND available_at <= :now AND expires_at > :now AND lease_until <= :now AND attempts < :maximum';
        $parameters = ['source' => $this->source, 'now' => $now, 'maximum' => self::MAX_ATTEMPTS];
        // No lock is held during SMTP. An atomic conditional update wins the lease.
        for ($race = 0; $race < 3; ++$race) {
            $id = $this->connection->createQueryBuilder()
                ->select('request_id')->from(RecoveryOutboxSchema::TABLE)
                ->where($due)->setParameters($parameters)
                ->orderBy('available_at', 'ASC')->addOrderBy('request_id', 'ASC')
                ->setMaxResults(1)->executeQuery()->fetchOne();
            if (false === $id) {
                return null;
            }
            $lease = bin2hex(random_bytes(16));
            $updated = $this->connection->executeStatement(
                'UPDATE '.RecoveryOutboxSchema::TABLE.' SET attempts = attempts + 1, lease_token = :lease, lease_until = :until WHERE '.$due.' AND request_id = :id',
                $parameters + ['lease' => $lease, 'until' => $now + self::LEASE_SECONDS, 'id' => $id],
            );
            if (1 !== (int) $updated) {
                continue;
            }
            $row = $this->connection->fetchAssociative(
                'SELECT payload, expires_at, attempts FROM '.RecoveryOutboxSchema::TABLE.' WHERE source = ? AND request_id = ? AND lease_token = ?',
                [$this->source, $id, $lease],
            );
            if (false !== $row && is_string($row['payload'])) {
                return new RecoveryOutboxClaim((string) $id, $lease, $row['payload'], (int) $row['expires_at'], (int) $row['attempts']);
            }
        }

        return false;
    }

    /** Remove the ciphertext but retain the opaque receipt until its deadline. */
    public function complete(RecoveryOutboxClaim $claim): bool
    {
        $this->requireCommittedConnection();

        return 1 === (int) $this->connection->executeStatement(
            'UPDATE '.RecoveryOutboxSchema::TABLE.' SET payload = NULL, lease_token = NULL, lease_until = 0 WHERE source = ? AND request_id = ? AND lease_token = ?',
            [$this->source, $claim->requestId, $claim->leaseToken],
        );
    }

    public function retry(RecoveryOutboxClaim $claim, int $now): bool
    {
        $this->requireCommittedConnection();
        $available = $now + min(300, 5 * (2 ** max(0, $claim->attempts - 1)));
        if ($claim->attempts >= self::MAX_ATTEMPTS || $available >= $claim->expiresAt) {
            return $this->complete($claim);
        }

        return 1 === (int) $this->connection->executeStatement(
            'UPDATE '.RecoveryOutboxSchema::TABLE.' SET available_at = ?, lease_token = NULL, lease_until = 0 WHERE source = ? AND request_id = ? AND lease_token = ?',
            [$available, $this->source, $claim->requestId, $claim->leaseToken],
        );
    }

    /** Clear expired/exhausted ciphertext, then delete expired opaque receipts. */
    public function purge(int $now, ?RetentionBatch $batch = null): int
    {
        $this->requireCommittedConnection();
        $batch ??= new RetentionBatch();
        $batch->apply(
            $this->connection, RecoveryOutboxSchema::TABLE, 'request_id',
            'source = ? AND payload IS NOT NULL AND (expires_at <= ? OR (attempts >= ? AND lease_until <= ?))',
            [$this->source, $now, self::MAX_ATTEMPTS, $now],
            'payload = NULL, lease_token = NULL, lease_until = 0',
        );

        return $batch->apply(
            $this->connection, RecoveryOutboxSchema::TABLE, 'request_id',
            'source = ? AND payload IS NULL AND receipt_until <= ?',
            [$this->source, $now],
        );
    }

    private function requireIssuanceTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Recovery outbox writes require the active host token transaction on the same connection.');
        }
    }

    private function requireCommittedConnection(): void
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Recovery delivery requires a committed connection, outside the host token transaction.');
        }
    }
}
