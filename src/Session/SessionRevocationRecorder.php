<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Psr\Log\LoggerInterface;

final readonly class SessionRevocationRecorder
{
    public function __construct(
        private ?ActivityStore $activity,
        private ?LoggerInterface $logger,
    ) {
    }

    public function record(string $subject, string $actor, bool $bulk, int $changed): void
    {
        if (null === $this->activity || $changed < 1) {
            return;
        }

        try {
            $this->activity->record($subject, $bulk ? ActivityType::SessionOthersRevoked : ActivityType::SessionRevoked, time(), $actor);
        } catch (\Throwable $exception) {
            $this->logger?->warning('Novora session revocation activity recording failed.', ['exception_type' => $exception::class]);
        }
    }
}
