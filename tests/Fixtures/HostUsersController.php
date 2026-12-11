<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Symfony\Component\HttpFoundation\Response;

final class HostUsersController
{
    public function index(): Response
    {
        return new Response('Host users');
    }
}
