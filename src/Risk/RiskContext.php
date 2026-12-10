<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

enum RiskContext: string
{
    case ClientProfile = 'client_profile';
    case Country = 'country';
}
