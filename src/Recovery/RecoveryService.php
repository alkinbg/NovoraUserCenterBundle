<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordOperation;
use Symfony\Component\Security\Core\User\UserInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;

final readonly class RecoveryService
{
    public function __construct(
        private RecoveryPersistence $persistence,
        private PasswordActivityRecorder $activity,
    ) {
    }

    public function issue(#[\SensitiveParameter] string $identifier): ?RecoveryDelivery
    {
        return $this->issueRequest(new RecoveryRequest($identifier));
    }

    public function issueRequest(#[\SensitiveParameter] RecoveryRequest $request): ?RecoveryDelivery
    {
        $result = $this->persistence->issueRequest($request);
        if (null !== $result->known) {
            $this->activity->record($result->known, PasswordOperation::ResetRequested);
        }
        if (null !== $result->delivery) {
            $this->activity->record($result->delivery->recipient->user, PasswordOperation::ResetIssued);
        }

        return $result->delivery;
    }

    public function prepareDelivery(#[\SensitiveParameter] RecoveryDeliveryPayload $payload): ?RecoveryDelivery
    {
        if ($payload->expiresAt <= time()) {
            return null;
        }
        $user = $this->resolve($payload->token);
        if (null === $user || $this->persistence->verifiedRecoveryAddress($user) !== $payload->email) {
            return null;
        }

        return new RecoveryDelivery(
            new RecoveryRecipient($user, $payload->email),
            new ResetPasswordToken($payload->token, new \DateTimeImmutable('@'.$payload->expiresAt), time()),
        );
    }

    public function resolve(#[\SensitiveParameter] string $token): ?UserInterface
    {
        return $this->persistence->resolve($token);
    }

    /** @param (\Closure(string): void)|null $onBreach */
    public function complete(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password, ?\Closure $onBreach = null): bool
    {
        $user = $this->persistence->complete($token, $password, $onBreach);
        if (null === $user) {
            return false;
        }
        $this->activity->record($user, PasswordOperation::ResetCompleted);

        return true;
    }
}
