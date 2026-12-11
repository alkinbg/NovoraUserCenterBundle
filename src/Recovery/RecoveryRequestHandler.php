<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Psr\Log\LoggerInterface;

final readonly class RecoveryRequestHandler
{
    public function __construct(
        private RecoveryService $recovery,
        private ?LoggerInterface $logger,
    ) {
    }

    public function __invoke(#[\SensitiveParameter] RecoveryRequest $request): void
    {
        try {
            $this->recovery->issueRequest($request);
        } catch (\Throwable $exception) {
            $this->logger?->error('Novora recovery issuance failed.', ['exception_type' => $exception::class]);
            // Do not attach the original exception: it may contain account data.
            throw new \RuntimeException('Recovery issuance failed.');
        }
    }
}
