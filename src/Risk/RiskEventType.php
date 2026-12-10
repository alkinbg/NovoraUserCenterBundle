<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

enum RiskEventType: string
{
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case RecoveryRequested = 'recovery_requested';
}
