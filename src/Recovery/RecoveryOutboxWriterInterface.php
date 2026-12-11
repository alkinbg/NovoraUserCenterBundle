<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Doctrine\DBAL\Connection;

/** Issuance-side contract: both calls must participate in the host token transaction. */
interface RecoveryOutboxWriterInterface
{
    public function connection(): Connection;

    public function hasReceipt(string $requestId): bool;

    public function record(string $requestId, #[\SensitiveParameter] ?RecoveryDelivery $delivery, int $receiptUntil, int $now): void;
}
