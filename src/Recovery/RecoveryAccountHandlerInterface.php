<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Host-owned account lookup and credential persistence. The token repository
 * and password write must use the same transaction and serialization boundary.
 */
interface RecoveryAccountHandlerInterface
{
    /** The exact connection used for account lookup, writes and serialization. */
    public function connection(): Connection;

    /** Resolve an eligible account and its verified, stored recovery address. */
    public function findRecipient(#[\SensitiveParameter] string $identifier): ?RecoveryRecipient;

    /** Return the current verified recovery address for this resolved account, or null. */
    public function verifiedRecoveryAddress(UserInterface $user): ?string;

    /** Refresh and check the actual account, including source, status and recovery eligibility. */
    public function canRecover(UserInterface $user): bool;

    /**
     * Serialize recovery operations and other credential/identity writes.
     * Own the outermost transaction on connection(), invoke the operation once,
     * return only after commit and roll back all writes on failure.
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
