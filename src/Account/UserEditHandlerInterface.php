<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Account;

use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The host owns writable fields, validation, business rules and persistence.
 * Forms must be named, POST-only, DTO-backed and reject unexpected fields.
 * Recheck target eligibility and business invariants when saving, inside the
 * host transaction. Never bind arbitrary request values to the user entity.
 */
interface UserEditHandlerInterface
{
    public function canEdit(UserInterface $actor, UserRecord $target): bool;

    public function createForm(UserRecord $target): FormInterface;

    public function save(UserInterface $actor, UserRecord $target, FormInterface $form): void;
}
