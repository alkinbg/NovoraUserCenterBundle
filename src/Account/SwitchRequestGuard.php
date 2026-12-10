<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Account;

use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Runs after routing and before the security firewall. The firewall, not
 * this listener, validates CSRF, authorizes the target and switches tokens.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 12)]
final readonly class SwitchRequestGuard
{
    public function __construct(
        private FirewallMap $firewalls,
        private UrlGeneratorInterface $urls,
        private string $landingRoute,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || 'novora_user_center_switch' !== $request->attributes->get('_route')) {
            return;
        }
        $firewall = $this->firewalls->getFirewallConfig($request);
        $config = $firewall?->getSwitchUser();
        if (null === $firewall || $firewall->isStateless() || !$firewall->isSecurityEnabled()
            || 'novora_user_center_switch' !== ($config['path'] ?? null)
            || AccountActionVoter::IMPERSONATE !== ($config['role'] ?? null)
            || '_novora_switch_user' !== ($config['parameter'] ?? null)
            || true !== ($config['enable_csrf'] ?? null)
            || '_csrf_token' !== ($config['csrf_parameter'] ?? null)
            || 'novora_user_center_switch' !== ($config['csrf_token_id'] ?? null)
            || 'security.csrf.token_manager' !== ($config['csrf_token_manager'] ?? null)) {
            throw new NotFoundHttpException('Novora impersonation is not configured on this firewall.');
        }

        $body = $request->request->all();
        $identifier = $body['_novora_switch_user'] ?? null;
        if (!$request->isMethod('POST') || $request->query->count() > 0
            || !is_string($identifier) || '' === $identifier || strlen($identifier) > 256 || !preg_match('//u', $identifier)
            || !is_string($body['_csrf_token'] ?? null)
            || array_diff(array_keys($body), ['_novora_switch_user', '_csrf_token'])) {
            throw new BadRequestHttpException('Invalid impersonation request.');
        }

        // Always use a trusted route, never an externally submitted redirect.
        $path = $this->urls->generate('_exit' === $identifier ? 'novora_user_center_index' : $this->landingRoute);
        $base = $request->getBaseUrl();
        if ('' !== $base && str_starts_with($path, $base.'/')) {
            $path = substr($path, strlen($base));
        }
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_starts_with($path, '/\\')) {
            throw new \LogicException('Impersonation requires a local landing route.');
        }
        $request->attributes->set('_target_path', $path);
    }
}
