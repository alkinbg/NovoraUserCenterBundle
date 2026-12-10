<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

final readonly class RiskObservation
{
    public function __construct(
        public RiskEventType $type,
        public int $occurredAt,
        public ?string $subjectKey = null,
        public ?string $targetKey = null,
        public ?string $clientKey = null,
        public ?string $clientProfile = null,
        public ?RiskLocation $location = null,
    ) {
        foreach ([$subjectKey, $targetKey, $clientKey, $clientProfile] as $key) {
            if (!RiskKeys::valid($key)) {
                throw new \InvalidArgumentException('Risk observations accept pseudonymous keys only.');
            }
        }
        if ($occurredAt < 1 || (RiskEventType::LoginSucceeded === $type && null === $subjectKey)
            || (RiskEventType::LoginSucceeded !== $type && (null !== $clientProfile || null !== $location))) {
            throw new \InvalidArgumentException('Invalid risk observation.');
        }
    }

    public function key(RiskScope $scope): ?string
    {
        return match ($scope) {
            RiskScope::Target => $this->targetKey,
            RiskScope::Client => $this->clientKey,
        };
    }

    public function context(RiskContext $context): ?string
    {
        return match ($context) {
            RiskContext::ClientProfile => $this->clientProfile,
            RiskContext::Country => $this->location?->country,
        };
    }
}
