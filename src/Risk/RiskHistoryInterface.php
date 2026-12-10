<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

/** Read-only, source-scoped history of prior observations. */
interface RiskHistoryInterface
{
    public function count(RiskEventType $type, RiskScope $scope, string $key, int $since, int $until): int;

    public function distinctTargets(string $clientKey, int $since, int $until, ?string $excluding = null): int;

    public function hasContext(string $subjectKey, RiskContext $context, ?string $value, int $since, int $until): bool;

    public function lastLogin(string $subjectKey, int $since, int $until): ?RiskObservation;
}
