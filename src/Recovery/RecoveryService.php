<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordOperation;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

final readonly class RecoveryService
{
    public function __construct(
        private RecoveryAccountHandlerInterface $accounts,
        private ResetPasswordHelperInterface $tokens,
        private PasswordPolicy $policy,
        private ValidatorInterface $validator,
        private PasswordActivityRecorder $activity,
        private RecoveryOutboxWriterInterface $outbox,
    ) {
    }

    public function issue(#[\SensitiveParameter] string $identifier): ?RecoveryDelivery
    {
        return $this->issueRequest(new RecoveryRequest($identifier));
    }

    public function issueRequest(#[\SensitiveParameter] RecoveryRequest $request): ?RecoveryDelivery
    {
        $now = time();
        if (!$request->isCurrent($now)) {
            return null;
        }
        [$known, $delivery] = $this->accounts->transactional(function () use ($request, $now): array {
            if ($this->outbox->hasReceipt($request->id)) {
                return [null, null];
            }
            $recipient = $this->accounts->findRecipient($request->identifier);
            $known = null;
            $delivery = null;
            if (null !== $recipient && $this->accounts->canRecover($recipient->user)) {
                $known = $recipient->user;
                try {
                    $delivery = new RecoveryDelivery($recipient, $this->tokens->generateResetToken($recipient->user));
                } catch (ResetPasswordExceptionInterface) {
                    // Account-level throttling is not an HTTP signal.
                }
            }

            // Even a no-delivery outcome receives an opaque, short-lived
            // receipt. Redelivering the issuance message must not mint a token.
            $this->outbox->record($request->id, $delivery, $request->requestedAt + RecoveryRequest::MAX_AGE, $now);

            return [$known, $delivery];
        });
        if (null !== $known) {
            $this->activity->record($known, PasswordOperation::ResetRequested);
        }
        if (null !== $delivery) {
            $this->activity->record($delivery->recipient->user, PasswordOperation::ResetIssued);
        }

        return $delivery;
    }

    public function prepareDelivery(#[\SensitiveParameter] RecoveryDeliveryPayload $payload): ?RecoveryDelivery
    {
        if ($payload->expiresAt <= time()) {
            return null;
        }
        $user = $this->resolve($payload->token);
        if (null === $user || $this->accounts->verifiedRecoveryAddress($user) !== $payload->email) {
            return null;
        }

        return new RecoveryDelivery(
            new RecoveryRecipient($user, $payload->email),
            new ResetPasswordToken($payload->token, new \DateTimeImmutable('@'.$payload->expiresAt), time()),
        );
    }

    public function resolve(#[\SensitiveParameter] string $token): ?UserInterface
    {
        if (!preg_match('/\A[A-Za-z0-9]{40}\z/', $token)) {
            return null;
        }

        try {
            $user = $this->tokens->validateTokenAndFetchUser($token);
        } catch (ResetPasswordExceptionInterface) {
            return null;
        }

        return $user instanceof UserInterface && $this->accounts->canRecover($user) ? $user : null;
    }

    public function complete(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): bool
    {
        $user = $this->accounts->transactional(function () use ($token, $password): ?UserInterface {
            $user = $this->resolve($token);
            if (null === $user || count($this->validator->validate($password, $this->policy->constraints($user))) > 0) {
                return null;
            }
            // Validate and consume while holding the same write serialization
            // boundary as the new password. Never commit one without the other.
            $this->tokens->removeResetRequest($token);
            $this->accounts->savePassword($user, $password);

            return $user;
        });
        if (null === $user) {
            return false;
        }
        $this->activity->record($user, PasswordOperation::ResetCompleted);

        return true;
    }
}
