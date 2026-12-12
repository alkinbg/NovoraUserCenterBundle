<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Novora\UserCenterBundle\Risk\RiskListener;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Twig\Environment;

final readonly class RecoveryController
{
    private const string SESSION_TOKEN = '_novora_recovery_token';

    public function __construct(
        private DirectoryConfiguration $configuration,
        private RecoverySettings $settings,
        private RecoveryService $recovery,
        private PasswordPolicy $policy,
        private FormFactoryInterface $forms,
        private CsrfTokenManagerInterface $csrf,
        private FirewallMap $firewalls,
        private TokenStorageInterface $tokens,
        private SenderInterface $queue,
        private RateLimiterFactoryInterface $requests,
        private RateLimiterFactoryInterface $completions,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
        private ?LoggerInterface $logger,
        private ?RiskListener $risk = null,
    ) {
        if ($queue instanceof SyncTransport) {
            throw new \InvalidArgumentException('Recovery requests require an asynchronous Messenger transport.');
        }
    }

    #[Route('/reset-password/request', name: 'novora_user_center_recovery_request', methods: ['GET', 'POST'])]
    public function request(#[\SensitiveParameter] Request $request): Response
    {
        $this->visitorSession($request);
        if ($request->isMethod('POST')) {
            $this->limit($this->requests, 'ip:'.$this->clientKey($request));
            $this->requireCsrf($request, 'recovery_request', 'novora_recovery_request');
        }
        $form = $this->forms->createNamedBuilder('recovery_request', FormType::class, null, [
            'method' => 'POST',
            'csrf_protection' => true,
            'csrf_token_id' => 'novora_recovery_request',
            'allow_extra_fields' => false,
            'translation_domain' => 'NovoraUserCenter',
        ])
            ->add('identifier', TextType::class, [
                'label' => 'recovery.identifier',
                'attr' => ['autocomplete' => 'username', 'maxlength' => 256],
                'constraints' => [
                    new Assert\NotBlank(),
                    new Assert\Length(max: 256, countUnit: Assert\Length::COUNT_BYTES),
                    new Assert\Regex(pattern: '/[\x00-\x1f\x7f]/', match: false),
                ],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($request->isMethod('POST') && $form->isSubmitted() && $form->isValid() && [] === $form->getExtraData()) {
            $identifier = $form->get('identifier')->getData();
            if (!is_string($identifier)) {
                throw new \LogicException('A valid recovery request must contain an identifier.');
            }
            $this->risk?->recoveryRequested($request, $identifier);
            // Apply identical admission rules to known and unknown identifiers.
            $key = 'identifier:'.hash('sha256', mb_strtolower(trim($identifier)));
            if ($this->requests->create($key)->consume()->isAccepted()) {
                try {
                    $this->queue->send(new Envelope(new RecoveryRequest($identifier)));
                } catch (\Throwable $exception) {
                    $this->logger?->error('Novora recovery queue unavailable.', ['exception_type' => $exception::class]);
                }
            }

            return $this->redirect('novora_user_center_recovery_check');
        }

        return $this->render('request', ['form' => $form->createView()], $request->isMethod('POST') ? 422 : 200);
    }

    #[Route('/reset-password/check-email', name: 'novora_user_center_recovery_check', methods: ['GET'])]
    public function check(Request $request): Response
    {
        $this->visitorSession($request);

        return $this->render('check');
    }

    #[Route('/reset-password/verify', name: 'novora_user_center_recovery_verify', methods: ['GET'])]
    public function verify(#[\SensitiveParameter] Request $request): Response
    {
        $session = $this->visitorSession($request);
        $this->limit($this->completions, 'ip:'.$this->clientKey($request));
        $token = $request->query->all()['token'] ?? null;
        $session->remove(self::SESSION_TOKEN);
        if (is_string($token) && preg_match('/\A[A-Za-z0-9]{40}\z/', $token)) {
            if (!$session->migrate(true)) {
                throw new ServiceUnavailableHttpException(null, 'Recovery session is unavailable.');
            }
            $session->set(self::SESSION_TOKEN, $token);
        }

        // Do not consume the token on GET; mail scanners may follow links.
        return $this->redirect('novora_user_center_recovery_complete');
    }

    #[Route('/reset-password/complete', name: 'novora_user_center_recovery_complete', methods: ['GET', 'POST'])]
    public function complete(#[\SensitiveParameter] Request $request): Response
    {
        $session = $this->visitorSession($request);
        $this->limit($this->completions, 'ip:'.$this->clientKey($request));
        $token = $session->get(self::SESSION_TOKEN);
        if (!is_string($token)) {
            return $this->render('invalid', status: 400);
        }
        $key = hash('sha256', $token);
        $this->limit($this->completions, 'token:'.$key);
        $tokenId = 'novora_recovery_complete_'.$key;
        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'recovery_complete', $tokenId);
        }

        $user = $this->recovery->resolve($token);
        if (null === $user) {
            $session->remove(self::SESSION_TOKEN);

            return $this->render('invalid', status: 400);
        }
        $form = $this->forms->createNamedBuilder('recovery_complete', FormType::class, null, [
            'method' => 'POST',
            'csrf_protection' => true,
            'csrf_token_id' => $tokenId,
            'allow_extra_fields' => false,
            'translation_domain' => 'NovoraUserCenter',
        ])
            ->add('new', RepeatedType::class, [
                'type' => PasswordType::class,
                'options' => ['attr' => ['autocomplete' => 'new-password']],
                'first_options' => ['label' => 'password.new'],
                'second_options' => ['label' => 'password.confirm'],
                'constraints' => [$this->policy->localConstraints($user)],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($request->isMethod('POST') && $form->isSubmitted() && $form->isValid() && [] === $form->getExtraData()) {
            $password = $form->get('new')->getData();
            if (!is_string($password)) {
                throw new \LogicException('A valid recovery form must contain a password.');
            }
            $login = $this->settings->localPath($this->urls->generate($this->settings->loginRoute));
            $onBreach = static function (string $message) use ($form): void {
                $form->get('new')->addError(new FormError($message));
            };
            if (!$this->recovery->complete($token, $password, $onBreach)) {
                if (count($form->getErrors(true)) > 0) {
                    return $this->render('complete', ['form' => $form->createView()], 422);
                }

                $session->remove(self::SESSION_TOKEN);

                return $this->render('invalid', status: 400);
            }
            $session->invalidate();

            return $this->privateResponse(new RedirectResponse($login, Response::HTTP_SEE_OTHER));
        }

        return $this->render('complete', ['form' => $form->createView()], $request->isMethod('POST') ? 422 : 200);
    }

    private function visitorSession(Request $request): SessionInterface
    {
        $firewall = $this->firewalls->getFirewallConfig($request);
        if (null === $firewall || $firewall->isStateless() || !$firewall->isSecurityEnabled()
            || !$request->hasSession() || null !== $this->tokens->getToken()?->getUser()) {
            throw new AccessDeniedException();
        }

        return $request->getSession();
    }

    private function clientKey(Request $request): string
    {
        return hash('sha256', $request->getClientIp() ?? 'unknown');
    }

    private function limit(RateLimiterFactoryInterface $factory, string $key): void
    {
        $limit = $factory->create($key)->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }

    private function requireCsrf(Request $request, string $name, string $tokenId): void
    {
        $submitted = $request->request->all()[$name] ?? null;
        $token = is_array($submitted) ? ($submitted['_token'] ?? null) : null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken($tokenId, $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        if ([$name] !== array_keys($request->request->all()) || [] !== $request->files->all()) {
            throw new AccessDeniedHttpException('Unexpected recovery input.');
        }
    }

    /** @param array<string, mixed> $context */
    private function render(string $template, array $context = [], int $status = 200): Response
    {
        return $this->privateResponse(new Response($this->twig->render('@NovoraUserCenter/recovery/'.$template.'.html.twig', $context + [
            'configuration' => $this->configuration,
        ]), $status));
    }

    private function redirect(string $route): Response
    {
        return $this->privateResponse(new RedirectResponse($this->settings->localPath($this->urls->generate($route)), Response::HTTP_SEE_OTHER));
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
