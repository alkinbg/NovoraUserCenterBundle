<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Password;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class PasswordChangeController
{
    public function __construct(
        private DirectoryConfiguration $configuration,
        private AuthorizationCheckerInterface $authorization,
        private TokenStorageInterface $tokens,
        private FormFactoryInterface $forms,
        private PasswordPolicy $policy,
        private PasswordChangeHandlerInterface $handler,
        private RateLimiterFactoryInterface $limiter,
        private PasswordActivityRecorder $activity,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private string $loginRoute,
        private CsrfTokenManagerInterface $csrf,
        private FirewallMap $firewalls,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/account/password', name: 'novora_user_center_change_password', methods: ['GET', 'POST'])]
    public function change(#[\SensitiveParameter] Request $request): Response
    {
        $firewall = $this->firewalls->getFirewallConfig($request);
        if (null === $firewall || $firewall->isStateless() || !$firewall->isSecurityEnabled()
            || !$this->authorization->isGranted('IS_AUTHENTICATED_FULLY') || $this->authorization->isGranted('IS_IMPERSONATOR') || !$request->hasSession()) {
            throw new AccessDeniedException();
        }
        $user = $this->tokens->getToken()?->getUser() ?? throw new AccessDeniedException();
        if (!$this->handler->canChange($user)) {
            throw new AccessDeniedException();
        }

        $key = hash('sha256', $this->handler->rateLimitKey($user));
        $tokenId = 'novora_password_'.$key;
        if ($request->isMethod('POST')) {
            $limit = $this->limiter->create($key)->consume();
            if (!$limit->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
            }
            $submitted = $request->request->all()['password'] ?? null;
            $token = is_array($submitted) ? ($submitted['_token'] ?? null) : null;
            if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken($tokenId, $token))) {
                throw new AccessDeniedException('Invalid CSRF token.');
            }
        }

        $form = $this->forms->createNamedBuilder('password', FormType::class, null, [
            'method' => 'POST',
            'csrf_protection' => true,
            'csrf_token_id' => $tokenId,
            'allow_extra_fields' => false,
            'translation_domain' => 'NovoraUserCenter',
        ])
            ->add('current', PasswordType::class, [
                'label' => 'password.current',
                'attr' => ['autocomplete' => 'current-password'],
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: PasswordPolicy::MAX_BYTES, countUnit: Assert\Length::COUNT_BYTES)],
            ])
            ->add('new', RepeatedType::class, [
                'type' => PasswordType::class,
                'options' => ['attr' => ['autocomplete' => 'new-password']],
                'first_options' => ['label' => 'password.new'],
                'second_options' => ['label' => 'password.confirm'],
                'constraints' => [$this->policy->constraints($user)],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($request->isMethod('POST') && $form->isSubmitted() && $form->isValid() && [] === $form->getExtraData()) {
            $current = $form->get('current')->getData();
            $new = $form->get('new')->getData();
            if (!is_string($current) || !is_string($new)) {
                throw new \LogicException('A valid password form must contain strings.');
            }
            // Resolve the destination before a host handler can commit a change.
            $loginPath = $this->urls->generate($this->loginRoute);
            if (!str_starts_with($loginPath, '/') || str_starts_with($loginPath, '//') || str_starts_with($loginPath, '/\\')) {
                throw new \LogicException('The password change login route must be local.');
            }
            if ($current === $new) {
                $form->get('new')->addError(new FormError($this->translator->trans('password.same', domain: 'NovoraUserCenter')));
            } elseif (!$this->handler->change($user, $current, $new)) {
                $form->get('current')->addError(new FormError($this->translator->trans('password.invalid_current', domain: 'NovoraUserCenter')));
            } else {
                $this->activity->record($user, PasswordOperation::Changed);
                $request->getSession()->invalidate();
                $this->tokens->setToken(null);

                return $this->privateResponse(new RedirectResponse($loginPath, Response::HTTP_SEE_OTHER));
            }
        }

        return $this->privateResponse(new Response($this->twig->render('@NovoraUserCenter/password/change.html.twig', [
            'configuration' => $this->configuration,
            'form' => $form->createView(),
        ]), $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
