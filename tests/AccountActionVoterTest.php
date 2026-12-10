<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Account\AccountActionVoter;
use Novora\UserCenterBundle\Account\ImpersonationAdapterInterface;
use Novora\UserCenterBundle\Account\UserEditHandlerInterface;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class AccountActionVoterTest extends TestCase
{
    /** @return iterable<string, array{list<string>, bool, bool, int}> */
    public static function editCases(): iterable
    {
        $all = ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_EDITOR'];
        yield 'allowed' => [$all, true, true, VoterInterface::ACCESS_GRANTED];
        yield 'host denied' => [$all, true, false, VoterInterface::ACCESS_DENIED];
        yield 'disabled' => [$all, false, true, VoterInterface::ACCESS_DENIED];
        yield 'missing edit role' => [['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN'], true, true, VoterInterface::ACCESS_DENIED];
        yield 'missing directory role' => [['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_EDITOR'], true, true, VoterInterface::ACCESS_DENIED];
        yield 'not fully authenticated' => [['ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_EDITOR'], true, true, VoterInterface::ACCESS_DENIED];
    }

    /** @param list<string> $permissions */
    #[DataProvider('editCases')]
    public function testEditingRequiresAllPermissionsAndHostApproval(array $permissions, bool $enabled, bool $allowed, int $result): void
    {
        $handler = $this->createStub(UserEditHandlerInterface::class);
        $handler->method('canEdit')->willReturn($allowed);
        $voter = new AccountActionVoter($this->configuration(), $this->decisions($permissions), $enabled ? $handler : null, null);

        self::assertSame($result, $voter->vote($this->actor(), new UserRecord('2', []), [AccountActionVoter::EDIT]));
    }

    /** @return iterable<string, array{string, list<string>, bool, bool, int}> */
    public static function switchCases(): iterable
    {
        $all = ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_IMPERSONATOR'];
        yield 'allowed' => ['viewer', $all, true, true, VoterInterface::ACCESS_GRANTED];
        yield 'host denied' => ['viewer', $all, true, false, VoterInterface::ACCESS_DENIED];
        yield 'disabled' => ['viewer', $all, false, true, VoterInterface::ACCESS_DENIED];
        yield 'self' => ['admin', $all, true, true, VoterInterface::ACCESS_DENIED];
        yield 'reserved exit' => ['_exit', $all, true, true, VoterInterface::ACCESS_DENIED];
        yield 'missing switch role' => ['viewer', ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN'], true, true, VoterInterface::ACCESS_DENIED];
        yield 'missing directory role' => ['viewer', ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_IMPERSONATOR'], true, true, VoterInterface::ACCESS_DENIED];
        yield 'not fully authenticated' => ['viewer', ['ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_IMPERSONATOR'], true, true, VoterInterface::ACCESS_DENIED];
    }

    /** @param list<string> $permissions */
    #[DataProvider('switchCases')]
    public function testSwitchRequiresAllPermissionsAndActualTargetApproval(string $identifier, array $permissions, bool $enabled, bool $allowed, int $result): void
    {
        $adapter = $this->createStub(ImpersonationAdapterInterface::class);
        $adapter->method('canImpersonate')->willReturn($allowed);
        $voter = new AccountActionVoter($this->configuration(), $this->decisions($permissions), null, $enabled ? $adapter : null);

        self::assertSame($result, $voter->vote($this->actor(), new InMemoryUser($identifier, null, ['ROLE_USER']), [AccountActionVoter::IMPERSONATE]));
    }

    public function testImpersonatedTokenCannotAuthorizeAnAccountAction(): void
    {
        $editor = $this->createMock(UserEditHandlerInterface::class);
        $editor->expects(self::never())->method('canEdit');
        $adapter = $this->createMock(ImpersonationAdapterInterface::class);
        $adapter->expects(self::never())->method('canImpersonate');
        $permissions = ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_EDITOR', 'ROLE_USER_CENTER_IMPERSONATOR'];
        $voter = new AccountActionVoter($this->configuration(), $this->decisions($permissions), $editor, $adapter);
        $token = new SwitchUserToken(new InMemoryUser('viewer', null, ['ROLE_USER']), 'main', ['ROLE_USER'], $this->actor());

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, new UserRecord('2', []), [AccountActionVoter::EDIT]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, new InMemoryUser('other', null, ['ROLE_USER']), [AccountActionVoter::IMPERSONATE]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['UNRELATED_PERMISSION']));
    }

    private function actor(): TokenInterface
    {
        $user = new InMemoryUser('admin', null, ['ROLE_USER_CENTER_ADMIN']);

        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }

    private function configuration(): DirectoryConfiguration
    {
        return new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']]);
    }

    /** @param list<string> $permissions */
    private function decisions(array $permissions): AccessDecisionManagerInterface
    {
        $decisions = $this->createStub(AccessDecisionManagerInterface::class);
        $decisions->method('decide')->willReturnCallback(static fn (TokenInterface $token, array $attributes): bool => [] === array_diff($attributes, $permissions));

        return $decisions;
    }
}
