<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Novora\UserCenterBundle\Activity\ActivityListener;
use Novora\UserCenterBundle\Avatar\AvatarAccountController;
use Novora\UserCenterBundle\Controller\DirectoryController;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Password\PasswordChangeController;
use Novora\UserCenterBundle\Recovery\RecoveryController;
use Novora\UserCenterBundle\Risk\RiskListener;
use Novora\UserCenterBundle\Security\PrivateResponseListener;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterController;
use Novora\UserCenterBundle\Session\SessionController;
use Novora\UserCenterBundle\Session\SessionGuard;
use Novora\UserCenterBundle\Tests\Fixtures\Account;
use Novora\UserCenterBundle\Tests\Fixtures\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class BundleIntegrationTest extends TestCase
{
    public function testDisabledInstallationRegistersNoOperationalServicesOrRoutes(): void
    {
        $kernel = new TestKernel('test_inactive', true, ['enabled' => false]);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            foreach ([DirectoryController::class, UserDirectoryInterface::class, ActivityListener::class, RiskListener::class, SessionGuard::class, PrivateResponseListener::class, RecoveryController::class, SecurityCenterController::class] as $service) {
                self::assertFalse($container->has($service), $service);
            }
            $routes = $container->get('router')->getRouteCollection();
            self::assertNull($routes->get('novora_user_center_index'));
            self::assertNotNull($routes->get('fixture_host_users'));
        } finally {
            $kernel->shutdown();
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidInstallations(): iterable
    {
        yield 'missing mapping' => [['enabled' => true], 'Configure novora_user_center.user_class or a custom adapter.'];
        yield 'missing columns' => [['enabled' => true, 'user_class' => Account::class], 'Configure at least one explicitly allowed column.'];
        yield 'inactive with existing directory' => [['enabled' => false, 'user_class' => Account::class], 'Inactive Novora installation cannot contain'];
        yield 'inactive with configured session guard' => [['enabled' => false, 'sessions' => ['identity_resolver' => 'app.session_identity']], 'Inactive Novora installation cannot contain'];
        yield 'inactive with configured recovery' => [['enabled' => false, 'recovery' => ['handler' => 'app.recovery']], 'Inactive Novora installation cannot contain'];
    }

    #[DataProvider('invalidInstallations')]
    public function testInvalidInstallationConfigurationFailsClosed(array $configuration, string $message): void
    {
        $kernel = new TestKernel('test_invalid_installation', true, $configuration);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        try {
            $kernel->boot();
        } finally {
            $kernel->shutdown();
        }
    }

    public function testMinimalConfigurationDoesNotExposeOptionalControllers(): void
    {
        $kernel = new TestKernel('test', true);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertTrue($container->has(DirectoryController::class));

            foreach ([
                AvatarAccountController::class,
                PasswordChangeController::class,
                RecoveryController::class,
                SecurityCenterController::class,
                SessionController::class,
            ] as $controller) {
                self::assertFalse($container->has($controller), $controller);
            }
        } finally {
            $kernel->shutdown();
        }
    }

    /** @return iterable<string, array{?string, int}> */
    public static function identities(): iterable
    {
        yield 'anonymous' => [null, 401];
        yield 'regular user' => ['regular', 403];
        yield 'authorized administrator' => ['admin', 200];
    }

    #[DataProvider('identities')]
    public function testRealFirewallAndDirectory(?string $identity, int $expectedStatus): void
    {
        $kernel = new TestKernel('test', true);

        try {
            $kernel->boot();
            $registry = $kernel->getContainer()->get('test.service_container')->get('doctrine');
            $manager = $registry->getManagerForClass(Account::class);
            self::assertInstanceOf(EntityManagerInterface::class, $manager);
            (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(Account::class)]);
            $manager->persist(new Account(1, 'alice@example.test', 'Alice', true, ['ROLE_USER']));
            $manager->flush();
            $manager->clear();

            $server = null === $identity ? [] : ['PHP_AUTH_USER' => $identity, 'PHP_AUTH_PW' => 'fixture-password'];
            $request = Request::create('/admin/user-center/users', 'GET', [], [], [], $server);
            $response = $kernel->handle($request);
            self::assertSame($expectedStatus, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertTrue($response->headers->hasCacheControlDirective('private'));
            self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            if (200 === $expectedStatus) {
                self::assertStringContainsString('alice@example.test', (string) $response->getContent());
                self::assertStringNotContainsString('fixture-not-a-real-password', (string) $response->getContent());
                self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            } else {
                self::assertStringNotContainsString('alice@example.test', (string) $response->getContent());
            }
            $kernel->terminate($request, $response);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testKeysetLinksKeepFiltersAndExplicitSortingUsesNumberedPages(): void
    {
        $kernel = new TestKernel('test', true, [
            'user_class' => Account::class,
            'columns' => ['email' => ['label' => 'Email', 'searchable' => true, 'sortable' => true]],
            'page_size' => 2,
            'keyset_pagination' => true,
        ]);
        try {
            $kernel->boot();
            $manager = $kernel->getContainer()->get('test.service_container')->get('doctrine')->getManagerForClass(Account::class);
            (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(Account::class)]);
            foreach ([1, 2, 3] as $id) {
                $manager->persist(new Account($id, $id.'@example.test', 'Fixture', true, ['ROLE_USER']));
            }
            $manager->flush();
            $manager->clear();
            $get = static function (string $url, int $status = 200) use ($kernel): string {
                $request = Request::create($url, 'GET', [], [], [], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'fixture-password']);
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                self::assertSame($status, $response->getStatusCode());

                return (string) $response->getContent();
            };
            $url = '/admin/user-center/users?q=example';
            $first = $get($url);
            self::assertStringNotContainsString('class="uc-stat"', $first);
            self::assertStringNotContainsString('rel="prev"', $first);
            self::assertSame(1, preg_match('/rel="next" href="([^"]+)"/', $first, $link));
            $next = html_entity_decode($link[1]);
            self::assertStringContainsString('q=example', $next);
            self::assertStringContainsString('after=2', $next);
            $last = $get($next);
            self::assertStringContainsString('3@example.test', $last);
            self::assertStringNotContainsString('rel="next"', $last);
            self::assertSame(1, preg_match('/rel="prev" href="([^"]+)"/', $last, $link));
            self::assertStringContainsString('1@example.test', $get(html_entity_decode($link[1])));
            self::assertStringContainsString('class="uc-stat"', $get($url.'&sort=email'));
            $get($url.'&after=bad', 400);
            $get($url.'&before=2&after=1', 400);
            $get($url.'&after[]=1', 400);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testMatchedRouteExceptionRetainsPrivateHeaders(): void
    {
        $kernel = new TestKernel('test', true);

        try {
            $request = Request::create('/admin/user-center/users/detail', 'GET', [], [], [], [
                'PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'fixture-password',
            ]);
            $response = $kernel->handle($request);
            self::assertSame(404, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('private'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
            self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            $kernel->terminate($request, $response);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testOversizedSearchShowsAnErrorWithoutLoadingTheDirectory(): void
    {
        $kernel = new TestKernel('test', true);

        try {
            // No account table: any accidental unfiltered lookup would fail.
            $request = Request::create('/admin/user-center/users', 'GET', ['q' => str_repeat('я', 201)], [], [], [
                'PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'fixture-password',
            ]);
            $response = $kernel->handle($request);
            self::assertSame(400, $response->getStatusCode());
            self::assertStringContainsString('Use up to 200 characters', (string) $response->getContent());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $kernel->terminate($request, $response);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testInstalledBundleCataloguesUseTheHostFallbackConfiguration(): void
    {
        $kernel = new TestKernel('test', true);

        try {
            $kernel->boot();
            $translator = $kernel->getContainer()->get('translator');
            self::assertSame('Users', $translator->trans('directory.title', domain: 'NovoraUserCenter', locale: 'en'));
            self::assertSame('Потребители', $translator->trans('directory.title', domain: 'NovoraUserCenter', locale: 'bg'));
            self::assertSame('Users', $translator->trans('directory.title', domain: 'NovoraUserCenter', locale: 'de'));
            self::assertSame('en', $kernel->getContainer()->getParameter('kernel.default_locale'));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testDedicatedPrefixDoesNotShadowHostRoutes(): void
    {
        $kernel = new TestKernel('test', true);

        try {
            $kernel->boot();
            $router = $kernel->getContainer()->get('router');
            foreach (['GET', 'POST'] as $method) {
                $router->getContext()->setMethod($method);
                self::assertSame('fixture_host_users', $router->match('/admin/users')['_route']);
            }
            $router->getContext()->setMethod('GET');
            self::assertSame('novora_user_center_index', $router->match('/admin/user-center/users')['_route']);
            self::assertSame('/admin/user-center/users', $router->generate('novora_user_center_index'));
        } finally {
            $kernel->shutdown();
        }
    }
}
