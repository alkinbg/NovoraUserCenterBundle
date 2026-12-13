<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Doctrine\DBAL\Connection;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\TooManyPasswordRequestsException;

/** @internal Owns the entire recovery write boundary. */
final readonly class RecoveryPersistence
{
    public function __construct(
        private RecoveryAccountHandlerInterface $accounts,
        private RecoveryTokenStoreInterface $tokens,
        private PasswordPolicy $policy,
        private ValidatorInterface $validator,
        private RecoveryOutboxWriterInterface $outbox,
        private ?ClockInterface $clock = null,
    ) {
        $this->connection();
    }

    public function issueRequest(#[\SensitiveParameter] RecoveryRequest $request): RecoveryIssuance
    {
        if (!$request->isCurrent($this->now())) {
            return new RecoveryIssuance(null, null);
        }

        return $this->transactional(function () use ($request): RecoveryIssuance {
            // The host may have waited for a lock past the receipt retention deadline.
            $now = $this->now();
            if (!$request->isCurrent($now) || $this->outbox->hasReceipt($request->id)) {
                return new RecoveryIssuance(null, null);
            }
            $recipient = $this->accounts->findRecipient($request->identifier);
            $known = null;
            $delivery = null;
            if (null !== $recipient && $this->accounts->canRecover($recipient->user)) {
                $known = $recipient->user;
                try {
                    $delivery = new RecoveryDelivery($recipient, $this->tokens->generateResetToken($recipient->user));
                } catch (TooManyPasswordRequestsException) {
                    // Account-level throttling is not an HTTP signal.
                }
            }

            // Even a no-delivery outcome receives an opaque, short-lived
            // receipt. Redelivering the issuance message must not mint a token.
            $this->outbox->record($request->id, $delivery, $request->requestedAt + RecoveryRequest::MAX_AGE, $now);

            return new RecoveryIssuance($known, $delivery);
        });
    }

    public function verifiedRecoveryAddress(UserInterface $user): ?string
    {
        return $this->accounts->verifiedRecoveryAddress($user);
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

    /** @param (\Closure(string): void)|null $onBreach */
    public function complete(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password, ?\Closure $onBreach = null): ?UserInterface
    {
        if (null !== ($check = $this->policy->breachCheck())) {
            $this->requireNoTransaction($this->connection());
            $user = $this->resolve($token);
            if (null === $user || count($this->validator->validate($password, $this->policy->localConstraints($user))) > 0) {
                return null;
            }
            $violations = $this->validator->validate($password, $check);
            if (count($violations) > 0) {
                $onBreach?->__invoke((string) $violations->get(0)->getMessage());

                return null;
            }
        }

        return $this->transactional(function () use ($token, $password): ?UserInterface {
            $user = $this->resolve($token);
            if (null === $user || count($this->validator->validate($password, $this->policy->localConstraints($user))) > 0) {
                return null;
            }
            // Validate and consume while holding the same write serialization
            // boundary as the new password. Never commit one without the other.
            $this->tokens->removeResetRequest($token);
            $this->accounts->savePassword($user, $password);

            return $user;
        });
    }

    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
    }

    private function connection(): Connection
    {
        $connection = $this->accounts->connection();
        if ($connection !== $this->tokens->connection() || $connection !== $this->outbox->connection()) {
            throw new \LogicException('Recovery accounts, token repository and outbox must share the exact same DBAL connection.');
        }

        return $connection;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    private function transactional(\Closure $operation): mixed
    {
        $connection = $this->connection();
        $this->requireNoTransaction($connection);

        $result = $this->accounts->transactional(function () use ($connection, $operation): mixed {
            $this->requireOuterTransaction($connection);
            $result = $operation();
            $this->requireOuterTransaction($connection);

            return $result;
        });
        $this->requireNoTransaction($connection);

        return $result;
    }

    private function requireNoTransaction(Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            throw new \LogicException('Recovery requires a committed connection outside its write boundary.');
        }
    }

    private function requireOuterTransaction(Connection $connection): void
    {
        if (1 !== $connection->getTransactionNestingLevel()) {
            throw new \LogicException('The host must keep the outermost recovery transaction active throughout the write.');
        }
    }
}
