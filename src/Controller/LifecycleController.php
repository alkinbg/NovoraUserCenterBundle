<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Controller;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Lifecycle\LifecycleAction;
use Novora\UserCenterBundle\Lifecycle\LifecycleActions;
use Novora\UserCenterBundle\Lifecycle\LifecycleActivityRecorder;
use Novora\UserCenterBundle\Lifecycle\LifecycleConflictException;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Lifecycle\UserLifecycleFormInterface;
use Novora\UserCenterBundle\Lifecycle\UserLifecycleHandlerInterface;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class LifecycleController
{
    public function __construct(
        private UserDirectoryInterface $directory,
        private DirectoryConfiguration $configuration,
        private AccountActions $accounts,
        private LifecycleActions $actions,
        private LifecycleActivityRecorder $activity,
        private Environment $twig,
        private FirewallMap $firewalls,
        private ?UserLifecycleHandlerInterface $handler,
        private ?UserLifecycleFormInterface $forms,
        private ?CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/users/lifecycle/{operation}', name: 'novora_user_center_lifecycle', requirements: ['operation' => 'create|roles|enable|disable|delete'], methods: ['GET', 'POST'])]
    public function manage(#[\SensitiveParameter] Request $request, string $operation, UrlGeneratorInterface $urls): Response
    {
        $this->accounts->requireDirectoryAccess();
        $kind = LifecycleOperation::tryFrom($operation);
        if (null === $kind || null === $this->handler || null === $this->forms || null === $this->csrf || !$this->actions->isEnabled($kind)) {
            throw new NotFoundHttpException();
        }
        $firewall = $this->firewalls->getFirewallConfig($request);
        if (null === $firewall || $firewall->isStateless() || !$firewall->isSecurityEnabled() || !$request->hasSession()) {
            throw new AccessDeniedException();
        }

        $query = $request->query->all();
        $target = null;
        if (LifecycleOperation::Create === $kind) {
            if ([] !== $query) {
                throw new BadRequestHttpException('Account creation does not accept a target.');
            }
        } else {
            $id = $query['id'] ?? null;
            if (array_diff(array_keys($query), ['id']) || !is_string($id) || '' === $id || strlen($id) > 256
                || !preg_match('//u', $id) || str_contains($id, "\0")) {
                throw new BadRequestHttpException('Invalid account target.');
            }
            $target = $this->directory->find($id) ?? throw new NotFoundHttpException();
        }
        $action = new LifecycleAction($kind, $target);
        if (!$this->actions->canPerform($action)) {
            throw new AccessDeniedException();
        }

        $confirmationMissing = false;
        if ($request->isMethod('POST')) {
            $body = $request->request->all();
            $token = $body['_novora_lifecycle_csrf'] ?? null;
            if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken($action->tokenId(), $token))) {
                throw new AccessDeniedException('Invalid CSRF token.');
            }
            $allowed = ['_novora_lifecycle_csrf', 'lifecycle'];
            if (LifecycleOperation::Delete === $kind) {
                $allowed[] = 'confirm_delete';
                $confirmationMissing = 'yes' !== ($body['confirm_delete'] ?? null);
            }
            if (array_diff(array_keys($body), $allowed) || [] !== $request->files->all()) {
                throw new BadRequestHttpException('Unexpected lifecycle input.');
            }
        }

        $form = $this->forms->createForm($action);
        if ('lifecycle' !== $form->getName() || 'POST' !== $form->getConfig()->getMethod()
            || !$form->getConfig()->getOption('csrf_protection', false) || $form->getConfig()->getOption('allow_extra_fields', false)) {
            throw new \LogicException('The host lifecycle form must be named lifecycle, POST-only, CSRF protected and reject extra fields.');
        }
        $form->handleRequest($request);

        $status = $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;
        $conflict = false;
        if ($request->isMethod('POST') && !$confirmationMissing && $form->isSubmitted() && $form->isValid() && [] === $form->getExtraData()) {
            $actor = $this->accounts->actor();
            try {
                $command = $this->forms->toCommand($action, $form);
                if ($command->operation() !== $kind || $command->targetId() !== $target?->id) {
                    throw new \LogicException('The lifecycle command must match the authorized operation and target.');
                }
                $id = $this->handler->execute($actor, $command);
                $this->activity->record($actor, $kind, $target->id ?? $id);
                $destination = LifecycleOperation::Delete === $kind
                    ? $urls->generate('novora_user_center_index')
                    : $urls->generate('novora_user_center_show', ['id' => $target->id ?? $id]);

                return $this->privateResponse(new RedirectResponse($destination, Response::HTTP_SEE_OTHER));
            } catch (LifecycleConflictException) {
                $conflict = true;
                $status = Response::HTTP_CONFLICT;
            }
        }

        return $this->privateResponse(new Response($this->twig->render('@NovoraUserCenter/lifecycle/manage.html.twig', [
            'configuration' => $this->configuration,
            'operation' => $kind,
            'record' => $target,
            'form' => $form->createView(),
            'lifecycle_csrf' => $this->csrf->getToken($action->tokenId())->getValue(),
            'confirmation_missing' => $confirmationMissing,
            'conflict' => $conflict,
        ]), $status));
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
