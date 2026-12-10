<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Doctrine\ORM\EntityManagerInterface;
use Novora\Demo\Entity\DemoAccount;
use Novora\UserCenterBundle\Account\ImpersonationAdapterInterface;
use Novora\UserCenterBundle\Account\UserEditHandlerInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;

/** Example only: an application's own policy, form and persistence. */
final readonly class DemoAccountActions implements UserEditHandlerInterface, ImpersonationAdapterInterface
{
    public function __construct(
        private EntityManagerInterface $manager,
        private FormFactoryInterface $forms,
    ) {
    }

    public function resolve(UserRecord $record): ?DemoAccount
    {
        $id = filter_var($record->id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $id || (string) $id !== $record->id) {
            return null;
        }

        return $this->manager->find(DemoAccount::class, $id);
    }

    public function canEdit(UserInterface $actor, UserRecord $target): bool
    {
        $account = $this->resolve($target);

        return null !== $account && $this->isRegularTarget($actor, $account);
    }

    public function canImpersonate(UserInterface $actor, UserInterface $target): bool
    {
        return $target instanceof DemoAccount && $target->isEnabled() && $this->isRegularTarget($actor, $target);
    }

    public function createForm(UserRecord $target): FormInterface
    {
        $account = $this->resolve($target) ?? throw new AccessDeniedException();

        return $this->forms->createNamedBuilder('profile', FormType::class, new DemoProfile($account->getDisplayName(), $account->getDepartment()), [
            'data_class' => DemoProfile::class,
            'method' => 'POST',
            'csrf_protection' => true,
            'allow_extra_fields' => false,
        ])
            ->add('displayName', TextType::class, ['label' => 'Display name'])
            ->add('department', TextType::class, ['label' => 'Department'])
            ->getForm();
    }

    public function save(UserInterface $actor, UserRecord $target, FormInterface $form): void
    {
        $profile = $form->getData();
        if (!$profile instanceof DemoProfile || !$form->isSubmitted() || !$form->isValid()
            || null === $profile->displayName || null === $profile->department) {
            throw new \LogicException('The profile form must be valid.');
        }

        $this->manager->wrapInTransaction(function () use ($actor, $target, $profile): void {
            $account = $this->resolve($target) ?? throw new AccessDeniedException();
            $this->manager->refresh($account);
            if (!$this->isRegularTarget($actor, $account)) {
                throw new AccessDeniedException();
            }
            $account->updateProfile($profile->displayName, $profile->department);
        });
    }

    private function isRegularTarget(UserInterface $actor, DemoAccount $target): bool
    {
        return $actor instanceof DemoAccount
            && $actor->getId() !== $target->getId()
            && [] === array_diff($target->getRoles(), ['ROLE_USER']);
    }
}
