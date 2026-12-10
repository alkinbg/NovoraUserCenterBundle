<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Password;

use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class PasswordPolicy
{
    public const int MAX_BYTES = 4096;

    /** @var 1|2|3|4 */
    private int $minStrength;

    public function __construct(
        private int $minLength = 15,
        private int $maxLength = 128,
        int $minStrength = 3,
        private bool $checkCompromised = false,
        private ?PasswordConstraintProviderInterface $additional = null,
    ) {
        if ($minLength < 8 || $maxLength < 64 || $maxLength > 1024 || $minLength > $maxLength || $minStrength < 1 || $minStrength > 4) {
            throw new \InvalidArgumentException('Invalid password policy.');
        }
        $this->minStrength = $minStrength;
    }

    /** Reuse in change, registration and host-owned recovery forms. */
    public function constraints(UserInterface $user): Assert\Sequentially
    {
        $constraints = [
            new Assert\NotBlank(),
            new Assert\Length(max: self::MAX_BYTES, countUnit: Assert\Length::COUNT_BYTES),
            new Assert\Length(min: $this->minLength, max: $this->maxLength),
            new Assert\PasswordStrength(minScore: $this->minStrength),
            ...($this->additional?->constraints($user) ?? []),
        ];
        if ($this->checkCompromised) {
            $constraints[] = new Assert\NotCompromisedPassword(skipOnError: false);
        }

        return new Assert\Sequentially($constraints);
    }
}
