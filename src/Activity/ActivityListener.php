<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Activity;

use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

final readonly class ActivityListener
{
    public function __construct(
        private ActivityStore $store,
        private ActivityConfiguration $configuration,
        private ActivityIdentityResolverInterface $identities,
        private TokenStorageInterface $tokens,
        private AuthenticationTrustResolverInterface $trust,
        private FirewallMap $firewalls,
        private ?LoggerInterface $logger,
    ) {
    }

    public function loginSucceeded(LoginSuccessEvent $event): void
    {
        $this->safely(function () use ($event): void {
            $authenticator = $event->getAuthenticator();
            if (!$authenticator instanceof InteractiveAuthenticatorInterface || !$authenticator->isInteractive()
                || !$this->configuration->tracks($event->getFirewallName())
                || $event->getAuthenticatedToken() instanceof SwitchUserToken
                || !$this->trust->isFullFledged($event->getAuthenticatedToken())
                || $event->getAuthenticatedToken() !== $this->tokens->getToken()
                || ($event->getResponse()?->getStatusCode() ?? 200) >= 400) {
                return;
            }
            $id = $this->identities->resolve($event->getUser());
            if (null !== $id) {
                $now = time();
                $this->store->record($id, ActivityType::LoginSucceeded, $now);
                $this->store->touch($id, $now);
            }
        });
    }

    public function loginFailed(LoginFailureEvent $event): void
    {
        $this->safely(function () use ($event): void {
            $authenticator = $event->getAuthenticator();
            if (!$authenticator instanceof InteractiveAuthenticatorInterface || !$authenticator->isInteractive()
                || !$this->configuration->tracks($event->getFirewallName())) {
                return;
            }
            $id = $this->identities->resolveFailedLogin($event);
            if (null !== $id) {
                $this->store->record($id, ActivityType::LoginFailed, time());
            }
        });
    }

    public function logout(LogoutEvent $event): void
    {
        $this->safely(function () use ($event): void {
            $token = $event->getToken();
            if (null === $token || null === $token->getUser()) {
                return;
            }
            $id = $this->identities->resolve($token->getUser());
            if (null === $id) {
                return;
            }
            if ($token instanceof SwitchUserToken) {
                $original = $token->getOriginalToken()->getUser();
                $actor = null === $original ? null : $this->identities->resolve($original);
                $this->store->record($id, ActivityType::ImpersonationLogout, time(), $actor);
            } else {
                $this->store->record($id, ActivityType::Logout, time());
            }
        });
    }

    public function switched(SwitchUserEvent $event): void
    {
        $this->safely(function () use ($event): void {
            $firewall = $this->firewalls->getFirewallConfig($event->getRequest());
            if (null === $firewall || !$this->configuration->tracks($firewall->getName())) {
                return;
            }
            $next = $event->getToken();
            $previous = $this->tokens->getToken();
            if ($next instanceof SwitchUserToken) {
                $target = $next->getUser();
                $actor = $next->getOriginalToken()->getUser();
                $type = ActivityType::ImpersonationStarted;
            } elseif ($previous instanceof SwitchUserToken && null !== $next) {
                $target = $previous->getUser();
                $actor = $next->getUser();
                $type = ActivityType::ImpersonationEnded;
            } else {
                return;
            }
            if (null === $target || null === $actor) {
                return;
            }
            $id = $this->identities->resolve($target);
            $actorId = $this->identities->resolve($actor);
            if (null !== $id && null !== $actorId) {
                $this->store->record($id, $type, time(), $actorId);
            }
        });
    }

    public function response(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || $event->getResponse()->getStatusCode() >= 400) {
            return;
        }

        $this->safely(function () use ($event): void {
            $request = $event->getRequest();
            $firewall = $this->firewalls->getFirewallConfig($request);
            if (null === $firewall || $firewall->isStateless() || !$this->configuration->tracks($firewall->getName())
                || !$request->hasSession()) {
                return;
            }
            $session = $request->getSession();
            if (!$session->isStarted() && !$request->hasPreviousSession()) {
                return;
            }
            $token = $this->tokens->getToken();
            if (null === $token || $token instanceof SwitchUserToken || !$this->trust->isFullFledged($token) || null === $token->getUser()) {
                return;
            }
            $id = $this->identities->resolve($token->getUser());
            if (null === $id) {
                return;
            }
            if (!$session->isStarted()) {
                return;
            }
            $key = ActivityIdentity::key($id);
            $sessionKey = '_novora_activity_'.hash('sha256', $this->configuration->source);
            $previous = $session->get($sessionKey);
            $now = time();
            if (is_array($previous) && $key === ($previous['key'] ?? null)
                && is_int($previous['at'] ?? null) && $previous['at'] <= $now
                && $previous['at'] > $now - $this->configuration->writeInterval) {
                return;
            }

            $this->store->touch($id, $now);
            $session->set($sessionKey, ['key' => $key, 'at' => $now]);
        });
    }

    /** Telemetry failure must not change the outcome of authentication or a business request. */
    private function safely(callable $operation): void
    {
        try {
            $operation();
        } catch (\Throwable $exception) {
            // Exception messages can contain SQL values, credentials or user identifiers.
            $this->logger?->warning('Novora activity recording failed.', ['exception_type' => $exception::class]);
        }
    }
}
