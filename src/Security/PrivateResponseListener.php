<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Security;

use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** @internal Protect matched bundle routes even when a firewall or exception creates the response. */
final class PrivateResponseListener
{
    public function __invoke(ResponseEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        if (!is_string($route) || !str_starts_with($route, 'novora_user_center_')) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $headers->set('Cache-Control', 'private, no-store');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');
        $headers->set('X-Content-Type-Options', 'nosniff');
    }
}
