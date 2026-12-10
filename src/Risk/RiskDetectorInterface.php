<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

interface RiskDetectorInterface
{
    /** Evaluate an observation against retained history; no authentication side effects. */
    public function detect(RiskObservation $event, RiskHistoryInterface $history): ?RiskFinding;
}
