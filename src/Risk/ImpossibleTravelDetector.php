<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

final readonly class ImpossibleTravelDetector implements RiskDetectorInterface
{
    public function __construct(
        private int $minimumDistanceKm = 500,
        private int $maximumSpeedKmh = 900,
        private int $window = 86400,
        private int $score = 80,
    ) {
        if ($minimumDistanceKm < 100 || $minimumDistanceKm > 20000
            || $maximumSpeedKmh < 100 || $maximumSpeedKmh > 10000
            || $window < 60 || $window > 86400 || $score < 1 || $score > 100) {
            throw new \InvalidArgumentException('Invalid impossible-travel rule.');
        }
    }

    public function detect(RiskObservation $event, RiskHistoryInterface $history): ?RiskFinding
    {
        if (RiskEventType::LoginSucceeded !== $event->type || null === $event->subjectKey || null === $event->location) {
            return null;
        }
        $previous = $history->lastLogin($event->subjectKey, $event->occurredAt - $this->window, $event->occurredAt);
        if (null === $previous || null === $previous->location || null === $event->clientKey
            || null === $previous->clientKey || $previous->clientKey === $event->clientKey) {
            return null;
        }
        $distance = $event->location->minimumDistance($previous->location);
        if (null === $distance || $distance < $this->minimumDistanceKm) {
            return null;
        }
        $elapsed = max(1, $event->occurredAt - $previous->occurredAt);
        $speed = (int) floor($distance * 3600 / $elapsed);
        if ($speed <= $this->maximumSpeedKmh) {
            return null;
        }

        return new RiskFinding('impossible_travel', $this->score, $event->subjectKey, $event->subjectKey, $this->window, $speed, $this->maximumSpeedKmh, $event->location->country, $previous->location->country);
    }
}
