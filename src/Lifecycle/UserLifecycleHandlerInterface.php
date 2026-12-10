<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The host owns account writes, role delegation, tenant boundaries and
 * concurrency. Never expose an arbitrary entity or untrusted role names.
 */
interface UserLifecycleHandlerInterface
{
    public function canPerform(UserInterface $actor, LifecycleAction $action): bool;

    /** A side-effect-free, named "lifecycle" Symfony POST form with explicit fields and CSRF. */
    public function createForm(LifecycleAction $action): FormInterface;

    /**
     * Recheck fresh actor/target permissions, self/protected accounts, allowed
     * roles and the last usable administrator invariant inside the write
     * transaction (with suitable serialization/locking). Commit before returning.
     *
     * Return the exact stable directory ID of the created or changed account,
     * including the previous ID for deletion. Throw LifecycleConflictException
     * for expected business conflicts; throw AccessDeniedException for denial.
     */
    public function execute(UserInterface $actor, LifecycleAction $action, FormInterface $form): string;
}
