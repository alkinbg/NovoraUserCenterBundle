<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Password\PasswordConstraintProviderInterface;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

final class PasswordPolicyTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function invalidPasswords(): iterable
    {
        yield 'blank' => [''];
        yield 'short' => ['short'];
        yield 'repeated characters' => [str_repeat('a', 24)];
        yield 'too long' => [str_repeat('a', 129)];
        yield 'too many bytes' => [str_repeat('a', 4097)];
    }

    #[DataProvider('invalidPasswords')]
    public function testDefaultPolicyRejectsInvalidPasswords(#[\SensitiveParameter] string $password): void
    {
        $constraints = (new PasswordPolicy())->constraints(new InMemoryUser('fixture', null));
        self::assertGreaterThan(0, Validation::createValidator()->validate($password, $constraints)->count());
    }

    public function testStrongPasswordPassesAndAdditionalHostConstraintIsApplied(): void
    {
        $user = new InMemoryUser('fixture', null);
        $password = 'Local-Synthetic-Fixture!7463#value';
        $validator = Validation::createValidator();
        self::assertCount(0, $validator->validate($password, (new PasswordPolicy())->constraints($user)));

        $provider = $this->createMock(PasswordConstraintProviderInterface::class);
        $provider->expects(self::once())->method('constraints')->with($user)->willReturn([new Assert\Regex(pattern: '/^Organization-/')]);
        $policy = new PasswordPolicy(additional: $provider);
        self::assertCount(1, $validator->validate($password, $policy->constraints($user)));
    }

    public function testExternalCheckIsExplicitlyOptInAndFailsClosed(): void
    {
        $user = new InMemoryUser('fixture', null);
        $default = (new PasswordPolicy())->constraints($user)->constraints;
        self::assertNotInstanceOf(Assert\NotCompromisedPassword::class, end($default));
        $enabled = (new PasswordPolicy(checkCompromised: true))->constraints($user)->constraints;
        $check = end($enabled);
        self::assertInstanceOf(Assert\NotCompromisedPassword::class, $check);
        self::assertFalse($check->skipOnError);
    }

    public function testInvalidLengthConfigurationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PasswordPolicy(minLength: 100, maxLength: 64);
    }
}
