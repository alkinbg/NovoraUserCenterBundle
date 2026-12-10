<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Lifecycle\LifecycleAction;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Lifecycle\LifecycleVoter;
use Novora\UserCenterBundle\Lifecycle\UserLifecycleHandlerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class LifecycleVoterTest extends TestCase
{
    /** @return iterable<string, array{LifecycleOperation, string}> */
    public static function permissions(): iterable
    {
        yield 'create' => [LifecycleOperation::Create, 'ROLE_USER_CENTER_CREATOR'];
        yield 'roles' => [LifecycleOperation::Roles, 'ROLE_USER_CENTER_ROLE_MANAGER'];
        yield 'enable' => [LifecycleOperation::Enable, 'ROLE_USER_CENTER_STATUS_MANAGER'];
        yield 'disable' => [LifecycleOperation::Disable, 'ROLE_USER_CENTER_STATUS_MANAGER'];
        yield 'delete' => [LifecycleOperation::Delete, 'ROLE_USER_CENTER_DELETER'];
    }

    #[DataProvider('permissions')]
    public function testEachOperationRequiresItsSpecificPermission(LifecycleOperation $operation, string $permission): void
    {
        $handler = $this->createStub(UserLifecycleHandlerInterface::class);
        $handler->method('canPerform')->willReturn(true);
        $action = $this->action($operation);
        $base = ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN'];
        $allowed = new LifecycleVoter($this->configuration(), $this->decisions([...$base, $permission]), $handler, [$operation->value]);
        $denied = new LifecycleVoter($this->configuration(), $this->decisions($base), $handler, [$operation->value]);
        $disabled = new LifecycleVoter($this->configuration(), $this->decisions([...$base, $permission]), $handler, []);

        self::assertSame($permission, $operation->permission());
        self::assertSame(VoterInterface::ACCESS_GRANTED, $allowed->vote($this->actor(), $action, [LifecycleVoter::PERFORM]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $denied->vote($this->actor(), $action, [LifecycleVoter::PERFORM]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $disabled->vote($this->actor(), $action, [LifecycleVoter::PERFORM]));
    }

    public function testHostCanDenyEvenPrivilegedActor(): void
    {
        $handler = $this->createStub(UserLifecycleHandlerInterface::class);
        $handler->method('canPerform')->willReturn(false);
        $voter = new LifecycleVoter($this->configuration(), $this->decisions(['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_DELETER']), $handler, ['delete']);

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->actor(), $this->action(LifecycleOperation::Delete), [LifecycleVoter::PERFORM]));
    }

    public function testImpersonationAndMissingBasePermissionsNeverReachHostPolicy(): void
    {
        $handler = $this->createMock(UserLifecycleHandlerInterface::class);
        $handler->expects(self::never())->method('canPerform');
        $permissions = ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_DELETER'];
        $action = $this->action(LifecycleOperation::Delete);
        $voter = new LifecycleVoter($this->configuration(), $this->decisions($permissions), $handler, ['delete']);
        $token = new SwitchUserToken(new InMemoryUser('viewer', null), 'main', ['ROLE_USER'], $this->actor());
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $action, [LifecycleVoter::PERFORM]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['UNRELATED_PERMISSION']));

        foreach ([['ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_DELETER'], ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_DELETER']] as $missing) {
            $voter = new LifecycleVoter($this->configuration(), $this->decisions($missing), $handler, ['delete']);
            self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->actor(), $action, [LifecycleVoter::PERFORM]));
        }
    }

    public function testTokenIsBoundToOperationAndTarget(): void
    {
        $first = new LifecycleAction(LifecycleOperation::Delete, new UserRecord('2', []));
        $second = new LifecycleAction(LifecycleOperation::Delete, new UserRecord('3', []));
        $disable = new LifecycleAction(LifecycleOperation::Disable, new UserRecord('2', []));
        self::assertNotSame($first->tokenId(), $second->tokenId());
        self::assertNotSame($first->tokenId(), $disable->tokenId());
        self::assertNotSame($first->tokenId(), $this->action(LifecycleOperation::Create)->tokenId());
    }

    public function testNonCreationRequiresTarget(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new LifecycleAction(LifecycleOperation::Delete);
    }

    public function testCreationRejectsExistingTarget(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new LifecycleAction(LifecycleOperation::Create, new UserRecord('2', []));
    }

    private function action(LifecycleOperation $operation): LifecycleAction
    {
        return new LifecycleAction($operation, LifecycleOperation::Create === $operation ? null : new UserRecord('2', []));
    }

    private function actor(): TokenInterface
    {
        return new UsernamePasswordToken(new InMemoryUser('admin', null), 'main', ['ROLE_USER_CENTER_ADMIN']);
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
