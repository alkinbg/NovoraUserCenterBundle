<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Directory\DirectoryAccess;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class DirectoryAccessTest extends TestCase
{
    /** @return iterable<string, array{bool, bool, bool}> */
    public static function contexts(): iterable
    {
        foreach ([false, true] as $fullyAuthenticated) {
            foreach ([false, true] as $hasRole) {
                foreach ([false, true] as $impersonating) {
                    yield sprintf('auth=%d role=%d impersonating=%d', $fullyAuthenticated, $hasRole, $impersonating) => [$fullyAuthenticated, $hasRole, $impersonating];
                }
            }
        }
    }

    #[DataProvider('contexts')]
    public function testDirectoryAndAdministrativeActionsShareTheSameRule(bool $fullyAuthenticated, bool $hasRole, bool $impersonating): void
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            'IS_AUTHENTICATED_FULLY' => $fullyAuthenticated,
            'ROLE_USER_CENTER_ADMIN' => $hasRole,
            'IS_IMPERSONATOR' => $impersonating,
            'ROLE_USER_CENTER_SECURITY' => true,
            default => false,
        });
        $access = new DirectoryAccess(new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']]), $authorization);
        $actions = new AccountActions($access, $authorization, new TokenStorage(), null, null);
        $center = new SecurityCenterAccess($access, $authorization, null);
        $expected = $fullyAuthenticated && $hasRole && !$impersonating;
        self::assertSame($expected, $access->isGranted());
        self::assertSame($expected, $center->canView());

        if (!$expected) {
            $this->expectException(AccessDeniedException::class);
        }
        $actions->requireDirectoryAccess();
    }
}
