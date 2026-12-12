<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Security;

use Symfony\Component\HttpFoundation\Response;

/** @internal Shared by response producers and the late kernel listener. */
final class PrivateResponseHeaders
{
    public static function apply(Response $response): Response
    {
        $headers = $response->headers;
        $headers->set('Cache-Control', 'private, no-store');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');
        $headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
