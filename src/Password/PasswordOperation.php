<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Password;

enum PasswordOperation: string
{
    case Changed = 'password_changed';
    case AdminChanged = 'password_admin_changed';
    case ResetRequested = 'password_reset_requested';
    case ResetIssued = 'password_reset_issued';
    case ResetCompleted = 'password_reset_completed';
}
