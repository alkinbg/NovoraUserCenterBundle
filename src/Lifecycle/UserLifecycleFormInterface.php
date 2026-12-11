<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

use Symfony\Component\Form\FormInterface;

/** HTTP adapter only; must never persist data or execute a command. */
interface UserLifecycleFormInterface
{
    /** A side-effect-free, named "lifecycle" Symfony POST form with explicit fields and CSRF. */
    public function createForm(LifecycleAction $action): FormInterface;

    /** Map a submitted, valid form to immutable typed input for the selected operation. */
    public function toCommand(LifecycleAction $action, #[\SensitiveParameter] FormInterface $form): LifecycleCommandInterface;
}
