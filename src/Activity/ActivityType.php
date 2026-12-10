<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Activity;

enum ActivityType: string
{
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case Logout = 'logout';
    case ImpersonationStarted = 'impersonation_started';
    case ImpersonationEnded = 'impersonation_ended';
    case ImpersonationLogout = 'impersonation_logout';
}
