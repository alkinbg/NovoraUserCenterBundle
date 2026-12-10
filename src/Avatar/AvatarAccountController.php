<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class AvatarAccountController
{
    public function __construct(
        private DirectoryConfiguration $configuration,
        private AuthorizationCheckerInterface $authorization,
        private TokenStorageInterface $tokens,
        private AvatarIdentityResolverInterface $identities,
        private LocalAvatarStore $store,
        private CsrfTokenManagerInterface $csrf,
        private FirewallMap $firewalls,
        private RateLimiterFactoryInterface $limiter,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
    ) {
    }

    #[Route('/account/avatar', name: 'novora_user_center_avatar_manage', methods: ['GET', 'POST'])]
    public function manage(Request $request): Response
    {
        $id = $this->identity($request);
        $tokenId = 'novora_avatar_'.hash('sha256', $id);
        $invalid = false;
        if ($request->isMethod('POST')) {
            $limit = $this->limiter->create(hash('sha256', $id))->consume();
            if (!$limit->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
            }
            $body = $request->request->all();
            $token = $body['_csrf_token'] ?? null;
            if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken($tokenId, $token))) {
                throw new AccessDeniedException('Invalid CSRF token.');
            }
            $operation = $body['operation'] ?? null;
            if ($request->query->count() > 0 || array_diff(array_keys($body), ['_csrf_token', 'operation'])
                || array_diff(array_keys($request->files->all()), ['avatar'])
                || !in_array($operation, ['upload', 'remove'], true)) {
                throw new BadRequestHttpException('Invalid avatar operation.');
            }
            if ('remove' === $operation) {
                if ([] !== $request->files->all()) {
                    throw new BadRequestHttpException('Unexpected avatar file.');
                }
                $this->store->remove($id);
            } else {
                $file = $request->files->all()['avatar'] ?? null;
                if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > AvatarImageProcessor::MAX_BYTES) {
                    $invalid = true;
                } else {
                    $bytes = @file_get_contents($file->getPathname(), false, null, 0, AvatarImageProcessor::MAX_BYTES + 1);
                    try {
                        if (false === $bytes) {
                            throw new \InvalidArgumentException('Avatar upload is unreadable.');
                        }
                        $this->store->replace($id, $bytes);
                    } catch (\InvalidArgumentException) {
                        $invalid = true;
                    }
                }
            }
            if (!$invalid) {
                return new RedirectResponse($this->urls->generate('novora_user_center_avatar_manage'), Response::HTTP_SEE_OTHER, ['Cache-Control' => 'private, no-store']);
            }
        }

        return new Response($this->twig->render('@NovoraUserCenter/avatar/manage.html.twig', [
            'configuration' => $this->configuration,
            'has_avatar' => $this->store->exists($id),
            'avatar_csrf' => $this->csrf->getToken($tokenId)->getValue(),
            'invalid' => $invalid,
        ]), $invalid ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    #[Route('/account/avatar/image', name: 'novora_user_center_own_avatar_image', methods: ['GET'])]
    public function image(Request $request): Response
    {
        return AvatarImageResponse::create($this->store->read($this->identity($request)));
    }

    private function identity(Request $request): string
    {
        $firewall = $this->firewalls->getFirewallConfig($request);
        if (null === $firewall || $firewall->isStateless() || !$firewall->isSecurityEnabled()
            || !$request->hasSession() || !$this->authorization->isGranted('IS_AUTHENTICATED_FULLY')
            || $this->authorization->isGranted('IS_IMPERSONATOR')) {
            throw new AccessDeniedException();
        }
        $user = $this->tokens->getToken()?->getUser() ?? throw new AccessDeniedException();
        $id = $this->identities->resolve($user);
        if (null === $id || '' === $id || strlen($id) > 256 || !preg_match('//u', $id) || str_contains($id, "\0")) {
            throw new AccessDeniedException();
        }

        return $id;
    }
}
