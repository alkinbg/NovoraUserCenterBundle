<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

/** A heuristic signal, not a probability or authorization decision. */
final readonly class RiskFinding
{
    public function __construct(
        public string $code,
        public int $score,
        public string $scopeKey,
        public ?string $subjectKey,
        public int $deduplicationWindow,
        public ?int $observed = null,
        public ?int $threshold = null,
        public ?string $country = null,
        public ?string $previousCountry = null,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $code)
            || $score < 1 || $score > 100 || !RiskKeys::valid($scopeKey) || !RiskKeys::valid($subjectKey)
            || $deduplicationWindow < 60 || $deduplicationWindow > 86400
            || (null !== $country && !preg_match('/\A[A-Z]{2}\z/', $country))
            || (null !== $previousCountry && !preg_match('/\A[A-Z]{2}\z/', $previousCountry))
            || (null !== $observed && $observed < 0) || (null !== $threshold && $threshold < 1)) {
            throw new \InvalidArgumentException('Invalid risk finding.');
        }
    }
}
