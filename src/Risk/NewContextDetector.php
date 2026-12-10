<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

final readonly class NewContextDetector implements RiskDetectorInterface
{
    public function __construct(
        private RiskConfiguration $configuration,
        private RiskContext $context,
        private int $score,
    ) {
        if ($score < 1 || $score > 100) {
            throw new \InvalidArgumentException('Invalid context risk score.');
        }
    }

    public function detect(RiskObservation $event, RiskHistoryInterface $history): ?RiskFinding
    {
        $subject = $event->subjectKey;
        $value = $event->context($this->context);
        if (RiskEventType::LoginSucceeded !== $event->type || null === $subject || null === $value) {
            return null;
        }
        $since = $this->configuration->cutoff($event->occurredAt);
        if (!$history->hasContext($subject, $this->context, null, $since, $event->occurredAt)
            || $history->hasContext($subject, $this->context, $value, $since, $event->occurredAt)) {
            return null;
        }
        $code = match ($this->context) {
            RiskContext::ClientProfile => 'unfamiliar_client',
            RiskContext::Country => 'new_country',
        };

        // Deduplicate repeated observations of this particular context.
        return new RiskFinding($code, $this->score, hash('sha256', $subject."\0".$value), $subject, 86400, country: RiskContext::Country === $this->context ? $value : null);
    }
}
