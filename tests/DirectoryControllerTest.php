<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Controller\DirectoryController;
use Novora\UserCenterBundle\Directory\DirectoryAccess;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryPage;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class DirectoryControllerTest extends TestCase
{
    /** @return iterable<string, array{bool, bool, bool}> */
    public static function deniedIdentities(): iterable
    {
        yield 'anonymous' => [false, false, false];
        yield 'authenticated regular user' => [true, false, false];
        yield 'impersonated administrator' => [true, true, true];
    }

    #[DataProvider('deniedIdentities')]
    public function testForbiddenDirectoryNeverQueriesUsers(bool $authenticated, bool $role, bool $impersonating): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::never())->method('search');
        $directory->expects(self::never())->method('find');
        $controller = $this->controller($directory, $authenticated, $role, $impersonating);
        $this->expectException(AccessDeniedException::class);
        $controller->index(Request::create('/admin/users'));
    }

    public function testAuthorizedPageIsNotCacheable(): void
    {
        $directory = $this->createStub(UserDirectoryInterface::class);
        $directory->method('search')->willReturn(new DirectoryPage([new UserRecord('1', ['email' => 'alice@example.test'])], 1, 1, 25));
        $response = $this->controller($directory, true, true, false)->index(Request::create('/admin/users'));
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertStringContainsString('alice@example.test', (string) $response->getContent());
    }

    public function testMalformedDetailIdDoesNotQueryDirectory(): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::never())->method('find');
        $this->expectException(NotFoundHttpException::class);
        $this->controller($directory, true, true, false)->show(Request::create('/admin/users/detail?id[]=1'));
    }

    public function testUnauthorizedDetailIsDeniedBeforeLookup(): void
    {
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::never())->method('find');
        $this->expectException(AccessDeniedException::class);
        $this->controller($directory, true, false, false)->show(Request::create('/admin/users/detail?id=1'));
    }

    private function controller(UserDirectoryInterface $directory, bool $authenticated, bool $role, bool $impersonating): DirectoryController
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            'IS_AUTHENTICATED_FULLY' => $authenticated,
            'ROLE_USER_CENTER_ADMIN' => $role,
            'IS_IMPERSONATOR' => $impersonating,
            default => false,
        });
        $twig = new Environment(new ArrayLoader(['@NovoraUserCenter/directory/index.html.twig' => '{{ page.items[0].values.email }}']));

        $configuration = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['email' => ['label' => 'Email']]);

        return new DirectoryController($directory, $configuration, $authorization, $twig, new DirectoryAccess($configuration, $authorization));
    }
}
