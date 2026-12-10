<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Psr\Log\LoggerInterface;

final readonly class RecoveryRequestHandler
{
    public function __construct(
        private RecoveryService $recovery,
        private RecoveryMailer $mailer,
        private ?LoggerInterface $logger,
    ) {
    }

    public function __invoke(#[\SensitiveParameter] RecoveryRequest $request): void
    {
        try {
            $delivery = $this->recovery->issue($request->identifier);
        } catch (\Throwable $exception) {
            $this->logger?->error('Novora recovery issuance failed.', ['exception_type' => $exception::class]);
            // Do not attach the original exception: it may contain account data.
            throw new \RuntimeException('Recovery issuance failed.');
        }
        if (null === $delivery) {
            return;
        }

        try {
            $this->mailer->send($delivery);
        } catch (\Throwable $exception) {
            // Do not retry issuance after committing a token. The host can
            // monitor failures and let the existing token/throttle expire.
            $this->logger?->error('Novora recovery email delivery failed.', ['exception_type' => $exception::class]);
        }
    }
}
