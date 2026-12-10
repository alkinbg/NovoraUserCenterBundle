<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

final readonly class SessionGuard
{
    public function __construct(
        private SessionConfiguration $configuration,
        private SessionStore $store,
        private SessionIdentityResolverInterface $identities,
        private FirewallMap $firewalls,
        private TokenStorageInterface $tokens,
        private AuthenticationTrustResolverInterface $trust,
        private UrlGeneratorInterface $urls,
        private string $loginRoute,
        private ?LoggerInterface $logger,
    ) {
    }

    /** Before the security firewall (priority 8), including its short-circuit endpoints. */
    public function beforeFirewall(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!$this->selected($request)) {
            return;
        }

        try {
            $firewall = $this->firewalls->getFirewallConfig($request);
            if (null === $firewall || $firewall->isStateless() || !$firewall->isSecurityEnabled() || !$request->hasSession()) {
                throw new \LogicException('Managed sessions require a security-enabled stateful firewall and server-side session.');
            }
            if (!$request->hasPreviousSession() && !$request->getSession()->isStarted()) {
                return;
            }
            $reference = $request->getSession()->get($this->configuration->sessionKey());
            if (null === $reference) {
                return;
            }
            $record = is_string($reference) ? $this->store->findActive($reference, time()) : null;
            if (null === $record) {
                $event->setResponse($this->ended($request));

                return;
            }
            $request->attributes->set($this->configuration->requestKey(), $record);
        } catch (\Throwable $exception) {
            $event->setResponse($this->unavailable($exception));
        }
    }

    /** After Symfony restores/authenticates the token, before ordinary controllers. */
    public function afterFirewall(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->selected($event->getRequest())) {
            return;
        }
        $request = $event->getRequest();

        try {
            $token = $this->tokens->getToken();
            if (null === $token || null === $token->getUser()) {
                $this->closeObservedSession($request);

                return;
            }
            $record = $this->checked($request);
            if (null === $record || !$this->owns($token, $record)) {
                $event->setResponse($this->ended($request));

                return;
            }
            $this->store->touch($record, time());
        } catch (\Throwable $exception) {
            $event->setResponse($this->unavailable($exception));
        }
    }

    /** Register only a fresh, successful interactive authentication, after session migration. */
    public function loginSucceeded(LoginSuccessEvent $event): void
    {
        if ($this->configuration->firewall !== $event->getFirewallName()) {
            return;
        }
        $request = $event->getRequest();
        $token = $event->getAuthenticatedToken();
        $authenticator = $event->getAuthenticator();

        try {
            if (!$authenticator instanceof InteractiveAuthenticatorInterface || !$authenticator->isInteractive()
                || $token instanceof SwitchUserToken || !$this->trust->isFullFledged($token)
                || !$request->hasSession()) {
                $this->clearAuthentication($request);
                $event->setResponse($this->privateResponse(new Response('Interactive sign-in is required.', Response::HTTP_FORBIDDEN)));

                return;
            }
            $id = $this->identities->resolve($event->getUser());
            if (null === $id) {
                $this->clearAuthentication($request);
                $event->setResponse($this->privateResponse(new Response('Managed sign-in is unavailable for this account.', Response::HTTP_FORBIDDEN)));

                return;
            }
            $previous = $request->attributes->get($this->configuration->requestKey());
            if ($previous instanceof SessionRecord) {
                $this->store->end($previous->reference, time());
            }
            $record = $this->store->register($id, SessionClient::fromUserAgent($request->headers->get('User-Agent')), time());
            $request->getSession()->set($this->configuration->sessionKey(), $record->reference);
            $request->attributes->set($this->configuration->requestKey(), $record);
        } catch (\Throwable $exception) {
            $this->clearAuthentication($request);
            $event->setResponse($this->unavailable($exception));
        }
    }

    /** The original account retains ownership across impersonation entry and exit. */
    public function switched(SwitchUserEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->selected($request)) {
            return;
        }
        $record = $this->checked($request);
        $token = $event->getToken();
        if (null === $record || null === $token || !$this->owns($token, $record)) {
            $this->clearAuthentication($request);

            throw new AccessDeniedHttpException('Managed session required.');
        }
    }

    public function logout(LogoutEvent $event): void
    {
        $this->closeObservedSession($event->getRequest());
    }

    /** Observe native user refresh failures and explicit local session invalidation. */
    public function response(ResponseEvent $event): void
    {
        if ($event->isMainRequest()
            && $event->getRequest()->attributes->get($this->configuration->requestKey()) instanceof SessionRecord
            && null === $this->tokens->getToken()?->getUser()) {
            $this->closeObservedSession($event->getRequest());
        }
    }

    public function checked(Request $request): ?SessionRecord
    {
        $record = $request->attributes->get($this->configuration->requestKey());

        return $record instanceof SessionRecord
            && $request->hasSession()
            && $record->reference === $request->getSession()->get($this->configuration->sessionKey())
            ? $record : null;
    }

    private function selected(Request $request): bool
    {
        return $this->configuration->firewall === $this->firewalls->getFirewallConfig($request)?->getName();
    }

    private function owns(TokenInterface $token, SessionRecord $record): bool
    {
        $owner = $token instanceof SwitchUserToken ? $token->getOriginalToken() : $token;
        $user = $owner->getUser();
        if ($owner instanceof SwitchUserToken || null === $user || !$this->trust->isFullFledged($owner)) {
            return false;
        }
        $id = $this->identities->resolve($user);

        return null !== $id && hash_equals($record->subjectKey, ActivityIdentity::key($id));
    }

    private function closeObservedSession(Request $request): void
    {
        $record = $request->attributes->get($this->configuration->requestKey());
        if (!$record instanceof SessionRecord) {
            return;
        }
        $request->attributes->remove($this->configuration->requestKey());

        try {
            $this->store->end($record->reference, time());
        } catch (\Throwable $exception) {
            // Local logout must still proceed; the host session handler invalidates its cookie.
            $this->logger?->error('Novora session closure recording failed.', ['exception_type' => $exception::class]);
        }
        if ($request->hasSession() && $request->getSession()->isStarted()
            && $record->reference === $request->getSession()->get($this->configuration->sessionKey())) {
            $request->getSession()->remove($this->configuration->sessionKey());
        }
    }

    private function clearAuthentication(Request $request): void
    {
        $this->closeObservedSession($request);
        $this->tokens->setToken(null);
        if ($request->hasSession()) {
            $request->getSession()->invalidate();
        }
    }

    private function ended(Request $request): Response
    {
        $this->clearAuthentication($request);
        $path = $this->urls->generate($this->loginRoute);
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/[\x00-\x20\x7f\\\\]/', $path)) {
            throw new \LogicException('The managed-session login route must be local.');
        }

        return $this->privateResponse(new RedirectResponse($path, Response::HTTP_SEE_OTHER));
    }

    private function unavailable(\Throwable $exception): Response
    {
        $this->logger?->error('Novora managed session verification unavailable.', ['exception_type' => $exception::class]);

        return $this->privateResponse(new Response('Session verification is temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE));
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
