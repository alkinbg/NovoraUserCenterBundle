<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

enum RiskScope: string
{
    case Target = 'target_key';
    case Client = 'client_key';
}
