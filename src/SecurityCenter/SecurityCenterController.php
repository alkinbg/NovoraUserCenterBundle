<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\SecurityCenter;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;

final readonly class SecurityCenterController
{
    public function __construct(
        private DirectoryConfiguration $configuration,
        private SecurityCenterAccess $access,
        private SecurityCenterReader $reader,
        private UserDirectoryInterface $directory,
        private int $limit,
        private Environment $twig,
    ) {
    }

    #[Route('/security', name: 'novora_user_center_security', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (!$this->access->canView()) {
            throw new AccessDeniedException();
        }

        try {
            $filter = SecurityCenterFilter::fromInput($request->query->all());
        } catch (\InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid security center filter.');
        }

        $target = null === $filter->subjectId ? null : ($this->directory->find($filter->subjectId) ?? throw new NotFoundHttpException('User not found.'));
        if (null !== $target && $target->id !== $filter->subjectId) {
            throw new NotFoundHttpException('User not found.');
        }
        $now = time();
        $response = new Response($this->twig->render('@NovoraUserCenter/security_center/index.html.twig', [
            'configuration' => $this->configuration,
            'filter' => $filter,
            'target' => $target,
            'sections' => $this->reader->read($filter, $target, $now),
            'snapshot_at' => $now,
            'limit' => $this->limit,
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
