<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Session;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class SessionController
{
    public function __construct(
        private DirectoryConfiguration $directoryConfiguration,
        private SessionConfiguration $configuration,
        private SessionGuard $guard,
        private SessionStore $store,
        private SessionIdentityResolverInterface $identities,
        private SessionAdminAccess $administration,
        private SessionRevocationRecorder $activity,
        private UserDirectoryInterface $directory,
        private AccountActions $accounts,
        private AuthorizationCheckerInterface $authorization,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
    ) {
    }

    #[Route('/account/sessions', name: 'novora_user_center_own_sessions', methods: ['GET', 'POST'])]
    public function own(Request $request): Response
    {
        if ([] !== $request->query->all()) {
            throw new BadRequestHttpException('Unexpected session target.');
        }

        return $this->manage($request, null);
    }

    public function admin(Request $request): Response
    {
        $this->accounts->requireDirectoryAccess();
        $id = $request->query->all()['id'] ?? null;
        if (array_diff(array_keys($request->query->all()), ['id'])
            || !is_string($id) || '' === $id || strlen($id) > 256 || !preg_match('//u', $id) || str_contains($id, "\0")) {
            throw new BadRequestHttpException('Invalid session target.');
        }
        $target = $this->directory->find($id) ?? throw new NotFoundHttpException();
        if (!$this->administration->canView($target)) {
            throw new AccessDeniedException();
        }

        return $this->manage($request, $target);
    }

    private function manage(Request $request, ?UserRecord $target): Response
    {
        if (!$this->authorization->isGranted('IS_AUTHENTICATED_FULLY') || $this->authorization->isGranted('IS_IMPERSONATOR')) {
            throw new AccessDeniedException();
        }
        $current = $this->guard->checked($request) ?? throw new AccessDeniedException();
        $actor = $this->identities->resolve($this->accounts->actor());
        if (null === $actor || !hash_equals($current->subjectKey, ActivityIdentity::key($actor))) {
            throw new AccessDeniedException();
        }
        $subject = $target->id ?? $actor;
        $canRevoke = null === $target || $this->administration->canRevoke($target);
        $route = null === $target ? 'novora_user_center_own_sessions' : 'novora_user_center_user_sessions';
        $parameters = null === $target ? [] : ['id' => $target->id];

        if ($request->isMethod('POST')) {
            if (!$canRevoke) {
                throw new AccessDeniedException();
            }
            $path = $this->urls->generate($route, $parameters);
            if (!str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/[\x00-\x20\x7f\\\\]/', $path)) {
                throw new \LogicException('Session management requires a local route.');
            }

            $this->revoke($request, $subject, $actor, $current);

            return $this->privateResponse(new RedirectResponse($path, Response::HTTP_SEE_OTHER));
        }
        $sessions = $this->store->forSubject($subject, time());
        $entries = [];
        foreach ($sessions as $session) {
            $entries[] = [
                'record' => $session,
                'current' => $current->reference === $session->reference,
                'token' => $canRevoke && $current->reference !== $session->reference
                    ? $this->csrf->getToken($this->tokenId($subject, $current->reference, 'one', $session->reference))->getValue() : null,
            ];
        }

        return $this->privateResponse(new Response($this->twig->render('@NovoraUserCenter/session/index.html.twig', [
            'configuration' => $this->directoryConfiguration,
            'target' => $target,
            'self_target' => $subject === $actor,
            'entries' => $entries,
            'can_revoke' => $canRevoke,
            'action' => $this->urls->generate($route, $parameters),
            'bulk_token' => $canRevoke ? $this->csrf->getToken($this->tokenId($subject, $current->reference, 'others', ''))->getValue() : null,
            'limit' => $this->configuration->listLimit,
            'idle_timeout' => $this->configuration->idleTimeout,
        ])));
    }

    private function revoke(Request $request, string $subject, string $actor, SessionRecord $current): void
    {
        $body = $request->request->all();
        $operation = $body['operation'] ?? null;
        $reference = $body['reference'] ?? '';
        $token = $body['_token'] ?? null;
        if (array_diff(array_keys($body), ['operation', 'reference', '_token']) || [] !== $request->files->all()
            || !is_string($operation) || !is_string($reference) || !is_string($token)
            || !in_array($operation, ['one', 'others'], true)
            || ('one' === $operation && !SessionRecord::validReference($reference))
            || ('others' === $operation && '' !== $reference)) {
            throw new BadRequestHttpException('Invalid session operation.');
        }
        if ($reference === $current->reference
            || !$this->csrf->isTokenValid(new CsrfToken($this->tokenId($subject, $current->reference, $operation, $reference), $token))) {
            throw new AccessDeniedException();
        }

        $changed = 'one' === $operation
            ? $this->store->revoke($subject, $reference, $current->reference, time())
            : $this->store->revokeOthers($subject, $current->reference, time());
        $this->activity->record($subject, $actor, 'others' === $operation, $changed);
    }

    private function tokenId(string $subject, string $current, string $operation, string $reference): string
    {
        return 'novora_sessions_'.hash('sha256', $this->configuration->source."\0".ActivityIdentity::key($subject)."\0".$current."\0".$operation."\0".$reference);
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
