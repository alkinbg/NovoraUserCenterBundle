<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Controller;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Account\UserEditHandlerInterface;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class EditController
{
    public function __construct(
        private UserDirectoryInterface $directory,
        private DirectoryConfiguration $configuration,
        private AccountActions $actions,
        private Environment $twig,
        private ?UserEditHandlerInterface $editor,
        private ?CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/users/edit', name: 'novora_user_center_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, UrlGeneratorInterface $urls): Response
    {
        $this->actions->requireDirectoryAccess();
        if (null === $this->editor || null === $this->csrf) {
            throw new NotFoundHttpException();
        }
        $id = $request->query->all()['id'] ?? null;
        $record = is_string($id) && '' !== $id && strlen($id) <= 256 && preg_match('//u', $id) ? $this->directory->find($id) : null;
        if (null === $record) {
            throw new NotFoundHttpException();
        }
        if (!$this->actions->canEdit($record)) {
            throw new AccessDeniedException();
        }

        $tokenId = 'novora_user_center_edit_'.hash('sha256', $record->id);
        if ($request->isMethod('POST')) {
            $submitted = $request->request->all()['_novora_edit_csrf'] ?? null;
            if (!is_string($submitted) || !$this->csrf->isTokenValid(new CsrfToken($tokenId, $submitted))) {
                throw new AccessDeniedException('Invalid CSRF token.');
            }
        }

        $form = $this->editor->createForm($record);
        if ('' === $form->getName() || 'POST' !== $form->getConfig()->getMethod()
            || $form->getConfig()->getOption('allow_extra_fields', false)) {
            throw new \LogicException('The host edit form must be named, POST-only and reject extra fields.');
        }
        $form->handleRequest($request);

        if ($request->isMethod('POST') && $form->isSubmitted() && $form->isValid() && [] === $form->getExtraData()) {
            $this->editor->save($this->actions->actor(), $record, $form);
            $response = new RedirectResponse($urls->generate('novora_user_center_show', ['id' => $record->id]), Response::HTTP_SEE_OTHER);
        } else {
            $response = new Response($this->twig->render('@NovoraUserCenter/account/edit.html.twig', [
                'configuration' => $this->configuration,
                'record' => $record,
                'form' => $form->createView(),
                'edit_csrf' => $this->csrf->getToken($tokenId)->getValue(),
            ]), $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
