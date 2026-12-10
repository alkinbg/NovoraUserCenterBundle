<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

final readonly class ThresholdDetector implements RiskDetectorInterface
{
    public function __construct(
        private string $code,
        private RiskEventType $type,
        private RiskScope $scope,
        private int $threshold,
        private int $window,
        private int $score,
        private bool $distinctTargets = false,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $code)
            || RiskEventType::LoginSucceeded === $type || $threshold < 2 || $threshold > 10000
            || $window < 60 || $window > 86400 || $score < 1 || $score > 100
            || ($distinctTargets && (RiskEventType::LoginFailed !== $type || RiskScope::Client !== $scope))) {
            throw new \InvalidArgumentException('Invalid risk threshold rule.');
        }
    }

    public function detect(RiskObservation $event, RiskHistoryInterface $history): ?RiskFinding
    {
        $key = $event->key($this->scope);
        if ($event->type !== $this->type || null === $key) {
            return null;
        }
        $since = $event->occurredAt - $this->window + 1;
        if ($this->distinctTargets) {
            if (null === $event->targetKey) {
                return null;
            }
            $count = 1 + $history->distinctTargets($key, $since, $event->occurredAt, $event->targetKey);
        } else {
            $count = 1 + $history->count($this->type, $this->scope, $key, $since, $event->occurredAt);
        }
        if ($count < $this->threshold) {
            return null;
        }

        return new RiskFinding($this->code, $this->score, $key, RiskScope::Target === $this->scope ? $event->subjectKey : null, $this->window, $count, $this->threshold);
    }
}
