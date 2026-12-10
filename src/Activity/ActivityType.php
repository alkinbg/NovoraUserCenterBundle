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
    case PasswordChanged = 'password_changed';
    case PasswordAdminChanged = 'password_admin_changed';
    case PasswordResetRequested = 'password_reset_requested';
    case PasswordResetIssued = 'password_reset_issued';
    case PasswordResetCompleted = 'password_reset_completed';
    case AccountCreated = 'account_created';
    case RolesChanged = 'roles_changed';
    case AccountEnabled = 'account_enabled';
    case AccountDisabled = 'account_disabled';
    case AccountDeleted = 'account_deleted';
    case SessionRevoked = 'session_revoked';
    case SessionOthersRevoked = 'session_others_revoked';
}
