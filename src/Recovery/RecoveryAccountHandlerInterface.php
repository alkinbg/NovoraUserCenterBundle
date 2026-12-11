<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Host-owned account lookup and credential persistence. The token repository
 * and password write must use the same transaction and serialization boundary.
 */
interface RecoveryAccountHandlerInterface
{
    /** Resolve an eligible account and its verified, stored recovery address. */
    public function findRecipient(#[\SensitiveParameter] string $identifier): ?RecoveryRecipient;

    /** Return the current verified recovery address for this resolved account, or null. */
    public function verifiedRecoveryAddress(UserInterface $user): ?string;

    /** Refresh and check the actual account, including source, status and recovery eligibility. */
    public function canRecover(UserInterface $user): bool;

    /**
     * Serialize recovery operations and other credential/identity writes.
     * Return only after commit; roll back token, outbox and credential changes on failure.
     *
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function transactional(\Closure $operation): mixed;

    /** Hash with the configured host hasher and persist inside the current transaction. */
    public function savePassword(UserInterface $user, #[\SensitiveParameter] string $password): void;
}
