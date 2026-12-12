<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

use Novora\UserCenterBundle\Security\PrivateResponseHeaders;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AvatarImageResponse
{
    public static function create(?string $png): Response
    {
        if (null === $png) {
            throw new NotFoundHttpException();
        }

        return PrivateResponseHeaders::apply(new Response($png, Response::HTTP_OK, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="avatar.png"',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]));
    }
}
