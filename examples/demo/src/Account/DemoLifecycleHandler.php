<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Novora\Demo\Entity\DemoAccount;
use Novora\Demo\Recovery\DemoResetPasswordRepository;
use Novora\UserCenterBundle\Lifecycle\LifecycleAction;
use Novora\UserCenterBundle\Lifecycle\LifecycleConflictException;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Lifecycle\UserLifecycleHandlerInterface;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Synthetic SQLite host policy. No privileged account can be mutated through
 * this handler. All lifecycle writes serialize on a shared database row.
 */
final readonly class DemoLifecycleHandler implements UserLifecycleHandlerInterface
{
    private const array DELEGATABLE_ROLES = ['ROLE_DEMO_REPORTS'];

    public function __construct(
        private EntityManagerInterface $manager,
        private FormFactoryInterface $forms,
        private UserPasswordHasherInterface $hasher,
        private PasswordPolicy $policy,
        private ValidatorInterface $validator,
        private DemoResetPasswordRepository $resetRequests,
    ) {
    }

    public function canPerform(UserInterface $actor, LifecycleAction $action): bool
    {
        if (!$actor instanceof DemoAccount || !$actor->isEnabled()
            || !in_array('ROLE_USER_CENTER_ADMIN', $actor->getRoles(), true)
            || !in_array($action->operation->permission(), $actor->getRoles(), true)) {
            return false;
        }
        if (LifecycleOperation::Create === $action->operation) {
            return true;
        }
        $target = $this->resolve($action);
        if (null === $target || $actor->getId() === $target->getId()
            || [] !== array_diff($target->getRoles(), ['ROLE_USER', ...self::DELEGATABLE_ROLES])) {
            return false;
        }

        return match ($action->operation) {
            LifecycleOperation::Roles => true,
            LifecycleOperation::Enable => !$target->isEnabled() && null !== $target->getPassword(),
            LifecycleOperation::Disable => $target->isEnabled(),
            LifecycleOperation::Delete => !$target->isEnabled(),
            default => false,
        };
    }

    public function createForm(LifecycleAction $action): FormInterface
    {
        $options = ['method' => 'POST', 'csrf_protection' => true, 'csrf_token_id' => $action->tokenId().'_form', 'allow_extra_fields' => false];
        if (LifecycleOperation::Create === $action->operation) {
            $options['data_class'] = DemoAccountDraft::class;
            $options['constraints'] = [new Assert\Callback(function (DemoAccountDraft $draft, ExecutionContextInterface $context): void {
                $context->getValidator()->inContext($context)->atPath('plainPassword')->validate(
                    $draft->plainPassword,
                    $this->policy->constraints($draft->account(0)),
                );
            })];

            return $this->forms->createNamedBuilder('lifecycle', FormType::class, new DemoAccountDraft(), $options)
                ->add('email', EmailType::class)
                ->add('displayName', TextType::class, ['label' => 'Display name'])
                ->add('department', TextType::class)
                ->add('plainPassword', RepeatedType::class, [
                    'type' => PasswordType::class,
                    'options' => ['attr' => ['autocomplete' => 'new-password']],
                    'first_options' => ['label' => 'Initial password'],
                    'second_options' => ['label' => 'Confirm initial password'],
                ])
                ->getForm();
        }
        $target = $this->resolve($action) ?? throw new AccessDeniedException();
        $builder = $this->forms->createNamedBuilder('lifecycle', FormType::class, [], $options);
        if (LifecycleOperation::Roles === $action->operation) {
            $builder->add('roles', ChoiceType::class, [
                'choices' => ['Demo reports' => 'ROLE_DEMO_REPORTS'],
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'data' => array_values(array_intersect($target->getRoles(), self::DELEGATABLE_ROLES)),
            ]);
        }

        return $builder->getForm();
    }

    public function execute(UserInterface $actor, LifecycleAction $action, #[\SensitiveParameter] FormInterface $form): string
    {
        if (!$actor instanceof DemoAccount || !$form->isSubmitted() || !$form->isValid()) {
            throw new AccessDeniedException();
        }
        try {
            return $this->manager->wrapInTransaction(function () use ($actor, $action, $form): string {
                $connection = $this->manager->getConnection();
                // SQLite acquires its write lock before reading actor/target state.
                if (1 !== $connection->executeStatement('UPDATE demo_lifecycle_guard SET next_id = next_id WHERE id = 1')) {
                    throw new \LogicException('The demo lifecycle sequence is missing.');
                }

                $freshActor = $this->manager->find(DemoAccount::class, $actor->getId());
                if (!$freshActor instanceof DemoAccount) {
                    throw new AccessDeniedException();
                }
                $this->manager->refresh($freshActor);
                $target = $this->resolve($action);
                if (null !== $target) {
                    $this->manager->refresh($target);
                }
                // Protect every privileged account, including all administrators,
                // in the serialized write, not just while rendering the form.
                if (!$this->canPerform($freshActor, $action)) {
                    throw new AccessDeniedException();
                }

                if (LifecycleOperation::Create === $action->operation) {
                    $draft = $form->getData();
                    if (!$draft instanceof DemoAccountDraft || null === $draft->plainPassword) {
                        throw new LifecycleConflictException();
                    }
                    $next = (int) $connection->fetchOne('SELECT next_id FROM demo_lifecycle_guard WHERE id = 1');
                    $account = $draft->account($next);
                    if (count($this->validator->validate($draft->plainPassword, $this->policy->constraints($account))) > 0
                        || null !== $this->manager->getRepository(DemoAccount::class)->findOneBy(['email' => $account->getUserIdentifier()])) {
                        throw new LifecycleConflictException();
                    }
                    $account->setPasswordHash($this->hasher->hashPassword($account, $draft->plainPassword));
                    $connection->executeStatement('UPDATE demo_lifecycle_guard SET next_id = next_id + 1 WHERE id = 1');
                    $this->manager->persist($account);

                    return (string) $account->getId();
                }

                if (null === $target) {
                    throw new AccessDeniedException();
                }
                // Invalidate outstanding links when account privileges or eligibility change.
                $this->resetRequests->removeRequests($target);
                switch ($action->operation) {
                    case LifecycleOperation::Roles:
                        $roles = $form->get('roles')->getData();
                        if (!is_array($roles) || [] !== array_diff($roles, self::DELEGATABLE_ROLES)) {
                            throw new AccessDeniedException();
                        }
                        $target->replaceRoles(array_values($roles));
                        break;
                    case LifecycleOperation::Enable:
                        $target->setEnabled(true);
                        break;
                    case LifecycleOperation::Disable:
                        $target->setEnabled(false);
                        break;
                    case LifecycleOperation::Delete:
                        $this->manager->remove($target);
                        break;
                    case LifecycleOperation::Create:
                        throw new \LogicException('Creation was already handled.');
                }

                return (string) $target->getId();
            });
        } catch (UniqueConstraintViolationException) {
            throw new LifecycleConflictException();
        }
    }

    private function resolve(LifecycleAction $action): ?DemoAccount
    {
        $id = $action->target?->id;
        $number = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $number || (string) $number !== $id) {
            return null;
        }

        return $this->manager->find(DemoAccount::class, $number);
    }
}
