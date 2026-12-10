<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

use Psr\Log\LoggerInterface;

final readonly class RiskMonitor
{
    /** @param list<RiskDetectorInterface> $detectors */
    public function __construct(
        private RiskStore $store,
        private array $detectors,
        private ?LoggerInterface $logger,
    ) {
    }

    /** Best-effort monitoring: never decide whether authentication is allowed. */
    public function observe(RiskObservation $event): void
    {
        $findings = [];
        foreach ($this->detectors as $detector) {
            try {
                $finding = $detector->detect($event, $this->store);
                if (null !== $finding) {
                    $findings[] = $finding;
                }
            } catch (\Throwable $exception) {
                $this->logger?->warning('Novora risk detector failed.', ['exception_type' => $exception::class]);
            }
        }

        try {
            $this->store->record($event);
        } catch (\Throwable $exception) {
            $this->logger?->warning('Novora risk observation failed.', ['exception_type' => $exception::class]);

            return;
        }

        foreach ($findings as $finding) {
            try {
                $this->store->alert($finding, $event->occurredAt);
            } catch (\Throwable $exception) {
                $this->logger?->warning('Novora risk alert recording failed.', ['exception_type' => $exception::class]);
            }
        }
    }
}
