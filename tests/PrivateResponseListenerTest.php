<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Security\PrivateResponseListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class PrivateResponseListenerTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function privateRoutes(): iterable
    {
        yield 'authentication challenge' => ['novora_user_center_index', 401];
        yield 'invalid CSRF' => ['novora_user_center_change_password', 403];
        yield 'missing avatar' => ['novora_user_center_avatar_image', 404];
        yield 'rate limited recovery' => ['novora_user_center_recovery_verify', 429];
        yield 'recovery failure' => ['novora_user_center_recovery_complete', 500];
        yield 'firewall redirect' => ['novora_user_center_switch', 302];
    }

    #[DataProvider('privateRoutes')]
    public function testMatchedSensitiveRouteCannotBeCached(string $route, int $status): void
    {
        $request = Request::create('/fixture');
        $request->attributes->set('_route', $route);
        $response = new Response('', $status, ['Cache-Control' => 'public, max-age=3600', 'Referrer-Policy' => 'unsafe-url']);
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
        (new PrivateResponseListener())($event);

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('max-age'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame($status, $response->getStatusCode());
    }

    public function testHostResponseIsNotChanged(): void
    {
        $request = Request::create('/news');
        $request->attributes->set('_route', 'host_news');
        $response = new Response('host', 200, ['Cache-Control' => 'public, max-age=3600']);
        (new PrivateResponseListener())(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame(3600, $response->getMaxAge());
        self::assertFalse($response->headers->has('Referrer-Policy'));
    }
}
