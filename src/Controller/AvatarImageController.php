<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Controller;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Avatar\AvatarImageResponse;
use Novora\UserCenterBundle\Avatar\LocalAvatarStore;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final readonly class AvatarImageController
{
    public function __construct(
        private AccountActions $actions,
        private UserDirectoryInterface $directory,
        private ?LocalAvatarStore $store,
    ) {
    }

    #[Route('/users/avatar/image', name: 'novora_user_center_avatar_image', methods: ['GET'])]
    public function image(Request $request): Response
    {
        $this->actions->requireDirectoryAccess();
        $id = $request->query->all()['id'] ?? null;
        if (null === $this->store || !is_string($id) || '' === $id || strlen($id) > 256
            || !preg_match('//u', $id) || str_contains($id, "\0")) {
            throw new NotFoundHttpException();
        }
        $record = $this->directory->find($id);
        if (null === $record) {
            throw new NotFoundHttpException();
        }

        return AvatarImageResponse::create($this->store->read($record->id));
    }
}
