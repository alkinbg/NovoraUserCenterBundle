<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Controller;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;

final readonly class DirectoryController
{
    public function __construct(
        private UserDirectoryInterface $directory,
        private DirectoryConfiguration $configuration,
        private AuthorizationCheckerInterface $authorization,
        private Environment $twig,
        private ?AccountActions $actions = null,
    ) {
    }

    #[Route('/users', name: 'novora_user_center_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $query = DirectoryQuery::fromInput($request->query->all(), $this->configuration);

        return $this->render('directory/index.html.twig', [
            'query' => $query,
            'params' => $query->parameters(),
            'page' => $this->directory->search($query),
        ]);
    }

    #[Route('/users/detail', name: 'novora_user_center_show', methods: ['GET'])]
    public function show(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $id = $request->query->all()['id'] ?? null;
        $record = is_string($id) && '' !== $id && strlen($id) <= 256 && preg_match('//u', $id) ? $this->directory->find($id) : null;
        if (null === $record) {
            throw new NotFoundHttpException('User not found.');
        }

        return $this->render('directory/show.html.twig', [
            'record' => $record,
            'can_edit' => $this->actions?->canEdit($record) ?? false,
            'switch_identifier' => $this->actions?->switchIdentifier($record),
        ]);
    }

    private function denyUnlessAllowed(): void
    {
        if (!$this->authorization->isGranted('IS_AUTHENTICATED_FULLY')
            || !$this->authorization->isGranted($this->configuration->accessRole)
            || $this->authorization->isGranted('IS_IMPERSONATOR')) {
            throw new AccessDeniedException();
        }
    }

    /** @param array<string, mixed> $context */
    private function render(string $template, array $context): Response
    {
        $response = new Response($this->twig->render('@NovoraUserCenter/'.$template, $context + ['configuration' => $this->configuration]));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
