<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Psr\Log\LoggerInterface;

final readonly class RecoveryDeliveryWorker
{
    public function __construct(
        private RecoveryOutboxStore $outbox,
        private RecoveryDeliveryCipher $cipher,
        private RecoveryService $recovery,
        private RecoveryMailer $mailer,
        private ?LoggerInterface $logger,
    ) {
    }

    /** Null: no due job or contention budget exhausted; true: handled; false: failed attempt (bounded retry or exhausted). */
    public function process(int $now): ?bool
    {
        $claim = $this->outbox->tryClaim($now);
        // Only back off after a full round of contested updates. Empty polls stay cheap.
        for ($retry = 0; false === $claim && $retry < 2; ++$retry) {
            usleep(random_int(1000, 5000) * (1 << $retry));
            $claim = $this->outbox->tryClaim(max($now, time()));
        }
        if (false === $claim) {
            $this->logger?->warning('Novora recovery polling paused after repeated lease contention.');

            return null;
        }
        if (null === $claim) {
            return null;
        }
        try {
            $payload = $this->cipher->open($claim->requestId, $claim->sealed);
            if (null === $payload || $payload->expiresAt !== $claim->expiresAt) {
                $this->logger?->error('Novora recovery outbox payload is invalid.');
                $this->outbox->complete($claim);

                return false;
            }
            if (null !== ($delivery = $this->recovery->prepareDelivery($payload))) {
                // No token issuance here. The exact committed token is reused.
                $this->mailer->send($delivery);
            }
        } catch (\Throwable $exception) {
            $this->logger?->error('Novora recovery delivery attempt failed.', ['exception_type' => $exception::class]);
            $this->outbox->retry($claim, max($now, time()));

            return false;
        }
        if (!$this->outbox->complete($claim)) {
            // Another worker reclaimed the lease (or maintenance cleared it).
            // SMTP may have accepted the same link, but this attempt cannot
            // acknowledge the newer lease or report a committed completion.
            $this->logger?->warning('Novora recovery delivery lease was lost before acknowledgement.');

            return false;
        }

        return true;
    }
}
