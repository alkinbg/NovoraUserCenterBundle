<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Controller;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Activity\ActivityReader;
use Novora\UserCenterBundle\Avatar\AvatarPresenter;
use Novora\UserCenterBundle\Directory\DirectoryAccess;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryPage;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\KeysetDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Lifecycle\LifecycleAction;
use Novora\UserCenterBundle\Lifecycle\LifecycleActions;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Security\PrivateResponseHeaders;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterAccess;
use Novora\UserCenterBundle\Session\SessionAdminAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Twig\Environment;

final readonly class DirectoryController
{
    public function __construct(
        private UserDirectoryInterface $directory,
        private DirectoryConfiguration $configuration,
        private AuthorizationCheckerInterface $authorization,
        private Environment $twig,
        private DirectoryAccess $access,
        private ?AccountActions $actions = null,
        private ?ActivityReader $activity = null,
        private ?AvatarPresenter $avatars = null,
        private ?LifecycleActions $lifecycle = null,
        private ?SessionAdminAccess $sessionAdmin = null,
        private ?SecurityCenterAccess $securityCenter = null,
    ) {
    }

    #[Route('/users', name: 'novora_user_center_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->access->requireGranted();
        $input = $request->query->all();
        $query = DirectoryQuery::fromInput($input, $this->configuration);
        $params = $query->parameters();
        if ($query->invalidSearch) {
            $page = new DirectoryPage([], 0, 1, $query->pageSize);
        } elseif ($this->configuration->keysetPagination && null === $query->sort && $this->directory instanceof KeysetDirectoryInterface) {
            $after = $input['after'] ?? null;
            $before = $input['before'] ?? null;
            if ((null !== $after && !is_string($after)) || (null !== $before && !is_string($before)) || (null !== $after && null !== $before)) {
                throw new BadRequestHttpException();
            }
            $page = $this->directory->slice($query, $after, $before) ?? throw new BadRequestHttpException();
            unset($params['page']);
        } else {
            $page = $this->directory->search($query);
        }
        $activityVisible = $this->activityVisible();

        return $this->render('directory/index.html.twig', [
            'can_view_security_center' => $this->securityCenter?->canView() ?? false,
            'query' => $query,
            'params' => $params,
            'page' => $page,
            'create_operation' => $this->lifecycle?->canPerform(new LifecycleAction(LifecycleOperation::Create)) ? LifecycleOperation::Create : null,
            'avatar_column' => $this->avatars?->nameColumn,
            'avatars' => $this->avatars?->page($page->items) ?? [],
            'activity_visible' => $activityVisible,
            'presence' => $activityVisible ? $this->activity?->presence($page->items, time()) : null,
        ], $query->invalidSearch ? Response::HTTP_BAD_REQUEST : Response::HTTP_OK);
    }

    #[Route('/users/detail', name: 'novora_user_center_show', methods: ['GET'])]
    public function show(Request $request): Response
    {
        $this->access->requireGranted();
        $id = $request->query->all()['id'] ?? null;
        $record = is_string($id) && '' !== $id && strlen($id) <= 256 && preg_match('//u', $id) ? $this->directory->find($id) : null;
        if (null === $record) {
            throw new NotFoundHttpException('User not found.');
        }

        $activityVisible = $this->activityVisible();
        $now = time();

        return $this->render('directory/show.html.twig', [
            'can_view_security_center' => $this->securityCenter?->canView() ?? false,
            'record' => $record,
            'lifecycle_operations' => $this->lifecycle?->available($record) ?? [],
            'avatar' => $this->avatars?->present($record),
            'can_edit' => $this->actions?->canEdit($record) ?? false,
            'can_view_sessions' => $this->sessionAdmin?->canView($record) ?? false,
            'switch_identifier' => $this->actions?->switchIdentifier($record),
            'activity_visible' => $activityVisible,
            'presence' => $activityVisible ? $this->activity?->presence([$record], $now) : null,
            'activity_history' => $activityVisible ? $this->activity?->history($record->id, $now) : null,
            'password_summary' => $activityVisible ? $this->activity?->passwordSummary($record->id, $now) : null,
        ]);
    }

    private function activityVisible(): bool
    {
        return null !== $this->activity && $this->authorization->isGranted('ROLE_USER_CENTER_ACTIVITY');
    }

    /** @param array<string, mixed> $context */
    private function render(string $template, array $context, int $status = Response::HTTP_OK): Response
    {
        $response = new Response($this->twig->render('@NovoraUserCenter/'.$template, $context + ['configuration' => $this->configuration]), $status);

        return PrivateResponseHeaders::apply($response);
    }
}
