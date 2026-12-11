<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Novora\UserCenterBundle\Lifecycle\LifecycleAction;
use Novora\UserCenterBundle\Lifecycle\LifecycleCommandInterface;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Lifecycle\LifecycleTargetCommand;
use Novora\UserCenterBundle\Lifecycle\UserLifecycleFormInterface;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** HTTP adapter: build the form and map validated fields, without account writes. */
final readonly class DemoLifecycleForm implements UserLifecycleFormInterface
{
    public function __construct(
        private FormFactoryInterface $forms,
        private PasswordPolicy $policy,
    ) {
    }

    public function createForm(LifecycleAction $action): FormInterface
    {
        $options = ['method' => 'POST', 'csrf_protection' => true, 'csrf_token_id' => $action->tokenId().'_form', 'allow_extra_fields' => false];
        if (LifecycleOperation::Create === $action->operation) {
            $options['data_class'] = DemoAccountDraft::class;
            $options['constraints'] = [new Assert\Callback(function (DemoAccountDraft $draft, ExecutionContextInterface $context): void {
                $context->getValidator()->inContext($context)->validate($draft->command());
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
        $target = $action->target ?? throw new AccessDeniedException();
        $builder = $this->forms->createNamedBuilder('lifecycle', FormType::class, [], $options);
        if (LifecycleOperation::Roles === $action->operation) {
            $builder->add('roles', ChoiceType::class, [
                'choices' => ['Demo reports' => 'ROLE_DEMO_REPORTS'],
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'data' => array_values(array_intersect(is_array($target->values['roles'] ?? null) ? $target->values['roles'] : [], ['ROLE_DEMO_REPORTS'])),
            ]);
        }

        return $builder->getForm();
    }

    public function toCommand(LifecycleAction $action, #[\SensitiveParameter] FormInterface $form): LifecycleCommandInterface
    {
        if (!$form->isSubmitted() || !$form->isValid() || [] !== $form->getExtraData()) {
            throw new \LogicException('A submitted valid lifecycle form is required.');
        }
        if (LifecycleOperation::Create === $action->operation) {
            $draft = $form->getData();
            if (!$draft instanceof DemoAccountDraft) {
                throw new \LogicException('Unexpected account creation form data.');
            }

            return $draft->command();
        }
        $id = $action->target?->id ?? throw new AccessDeniedException();
        if (LifecycleOperation::Roles === $action->operation) {
            $roles = $form->get('roles')->getData();
            if (!is_array($roles)) {
                throw new \LogicException('Unexpected role assignment form data.');
            }

            return new DemoRolesCommand($id, array_values($roles));
        }

        return new LifecycleTargetCommand($action->operation, $id);
    }
}
