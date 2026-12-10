<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Novora\UserCenterBundle\Activity\ActivityIdentityResolverInterface;
use Novora\UserCenterBundle\Session\SessionClient;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final readonly class RiskListener
{
    public function __construct(
        private RiskConfiguration $configuration,
        private RiskKeys $keys,
        private RiskMonitor $monitor,
        private ActivityIdentityResolverInterface $identities,
        private TokenStorageInterface $tokens,
        private AuthenticationTrustResolverInterface $trust,
        private FirewallMap $firewalls,
        private ?GeoLocationProviderInterface $geolocation,
        private bool $locateCoordinates,
        private ?LoggerInterface $logger,
    ) {
    }

    public function loginSucceeded(LoginSuccessEvent $event): void
    {
        $this->safely(function () use ($event): void {
            $authenticator = $event->getAuthenticator();
            $token = $event->getAuthenticatedToken();
            if (!$this->configuration->tracks($event->getFirewallName())
                || !$authenticator instanceof InteractiveAuthenticatorInterface || !$authenticator->isInteractive()
                || $token instanceof SwitchUserToken || !$this->trust->isFullFledged($token)
                || $token !== $this->tokens->getToken() || ($event->getResponse()?->getStatusCode() ?? 200) >= 400) {
                return;
            }
            $id = $this->identities->resolve($event->getUser());
            if (null === $id) {
                return;
            }
            $request = $event->getRequest();
            $ip = RiskKeys::normalizeIp($request->getClientIp());
            $client = SessionClient::fromUserAgent($request->headers->get('User-Agent'));
            $profile = 'Unknown' === $client->browser || 'Unknown' === $client->platform
                ? null : $this->keys->profile($client->browser."\0".$client->platform."\0".$client->device);
            $this->monitor->observe(new RiskObservation(
                RiskEventType::LoginSucceeded,
                time(),
                ActivityIdentity::key($id),
                $this->keys->target($id, null),
                $this->keys->client($ip),
                $profile,
                $this->location($ip),
            ));
        });
    }

    public function loginFailed(LoginFailureEvent $event): void
    {
        $this->safely(function () use ($event): void {
            $authenticator = $event->getAuthenticator();
            if (!$this->configuration->tracks($event->getFirewallName())
                || !$authenticator instanceof InteractiveAuthenticatorInterface || !$authenticator->isInteractive()) {
                return;
            }
            $id = null;

            try {
                $id = $this->identities->resolveFailedLogin($event);
            } catch (\Throwable $exception) {
                $this->logger?->warning('Novora failed-login identity resolution failed.', ['exception_type' => $exception::class]);
            }
            $badge = $event->getPassport()?->getBadge(UserBadge::class);
            $submitted = $badge instanceof UserBadge ? $badge->getUserIdentifier() : null;
            $this->monitor->observe(new RiskObservation(
                RiskEventType::LoginFailed,
                time(),
                null === $id ? null : ActivityIdentity::key($id),
                $this->keys->target($id, $submitted),
                $this->keys->client($event->getRequest()->getClientIp()),
            ));
        });
    }

    /** Call after validation and IP admission, before account lookup or identifier admission. */
    public function recoveryRequested(#[\SensitiveParameter] Request $request, #[\SensitiveParameter] string $identifier): void
    {
        $this->safely(function () use ($request, $identifier): void {
            $firewall = $this->firewalls->getFirewallConfig($request);
            if (null === $firewall || !$this->configuration->tracks($firewall->getName())) {
                return;
            }
            $this->monitor->observe(new RiskObservation(
                RiskEventType::RecoveryRequested,
                time(),
                targetKey: $this->keys->target(null, $identifier),
                clientKey: $this->keys->client($request->getClientIp()),
            ));
        });
    }

    private function location(#[\SensitiveParameter] ?string $ip): ?RiskLocation
    {
        if (null === $this->geolocation || null === $ip || false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return null;
        }

        try {
            $location = $this->geolocation->locate($ip);

            return null === $location || $this->locateCoordinates ? $location : new RiskLocation($location->country);
        } catch (\Throwable $exception) {
            $this->logger?->warning('Novora geolocation unavailable.', ['exception_type' => $exception::class]);

            return null;
        }
    }

    private function safely(callable $operation): void
    {
        try {
            $operation();
        } catch (\Throwable $exception) {
            $this->logger?->warning('Novora risk monitoring failed.', ['exception_type' => $exception::class]);
        }
    }
}
