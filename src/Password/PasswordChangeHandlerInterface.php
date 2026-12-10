<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Password;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Host-owned password persistence. Recheck account eligibility and verify the
 * current password against fresh state, then hash using the configured Symfony
 * hasher and commit atomically (lock or compare-and-swap). Return true only
 * after commit, false for rejected credentials or concurrent changes.
 * Never log either plaintext password or its hash.
 */
interface PasswordChangeHandlerInterface
{
    public function canChange(UserInterface $user): bool;

    /** Return a stable, source-scoped account identifier for rate limiting. */
    public function rateLimitKey(UserInterface $user): string;

    public function change(UserInterface $user, #[\SensitiveParameter] string $currentPassword, #[\SensitiveParameter] string $newPassword): bool;
}
