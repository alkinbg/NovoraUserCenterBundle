<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Controller;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class SwitchController
{
    #[Route('/users/switch', name: 'novora_user_center_switch', methods: ['POST'])]
    public function switchUser(): never
    {
        // The native Symfony firewall handles successful switches and exits.
        // Reaching this controller means that no switch took place.
        throw new NotFoundHttpException();
    }
}
