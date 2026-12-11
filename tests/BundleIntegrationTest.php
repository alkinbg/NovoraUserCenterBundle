<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Novora\UserCenterBundle\Avatar\AvatarAccountController;
use Novora\UserCenterBundle\Controller\DirectoryController;
use Novora\UserCenterBundle\Password\PasswordChangeController;
use Novora\UserCenterBundle\Recovery\RecoveryController;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterController;
use Novora\UserCenterBundle\Session\SessionController;
use Novora\UserCenterBundle\Tests\Fixtures\Account;
use Novora\UserCenterBundle\Tests\Fixtures\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class BundleIntegrationTest extends TestCase
{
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
            $request = Request::create('/admin/users', 'GET', [], [], [], $server);
            $response = $kernel->handle($request);
            self::assertSame($expectedStatus, $response->getStatusCode());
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
}
