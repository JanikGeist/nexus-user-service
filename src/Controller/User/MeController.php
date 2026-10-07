<?php

namespace App\Controller\User;

use App\Http\FieldValidationException;
use App\Http\RequestBody;
use App\Repository\ServiceEntryRepository;
use App\Repository\UserRepository;
use App\Security\ForwardedIdentity;
use App\Service\UserProvisioner;
use App\Service\UserService;
use App\View\ServiceEntryView;
use App\View\UserView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MeController extends AbstractController
{
    public function __construct(
        private UserRepository $userRepository,
        private ServiceEntryRepository $serviceEntryRepository,
        private UserService $userService,
        private UserProvisioner $userProvisioner,
    ) {}

    #[Route('/me', name: 'nexus_user_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] ForwardedIdentity $identity): JsonResponse
    {
        // Lazy provisioning: GET /me is the first call after every login, so a
        // missing local record means a first-time user — create it here.
        $user = $this->userProvisioner->findOrCreate(
            $identity->getUserId(),
            $identity->getUsername() !== '' ? $identity->getUsername() : $identity->getUserId(),
            $identity->getEmail(),
        );

        return $this->json(UserView::of($user));
    }

    /** The dashboard cards the caller's roles allow. */
    #[Route('/me/services', name: 'nexus_user_me_services', methods: ['GET'])]
    public function services(#[CurrentUser] ForwardedIdentity $identity): JsonResponse
    {
        $entries = $this->serviceEntryRepository->findAccessibleByRoles($identity->getExplicitRoles());

        return $this->json(['items' => array_map(ServiceEntryView::card(...), $entries)]);
    }

    #[Route('/me', name: 'nexus_user_me_update', methods: ['PATCH'])]
    public function update(#[CurrentUser] ForwardedIdentity $identity, Request $request): JsonResponse
    {
        $user = $this->ownUser($identity);
        $this->userService->selfUpdate($user, RequestBody::fields($request, UserService::SELF_UPDATE_FIELDS));

        return $this->json(UserView::of($user));
    }

    #[Route('/me/avatar', name: 'nexus_user_me_avatar_upload', methods: ['POST'])]
    public function uploadAvatar(#[CurrentUser] ForwardedIdentity $identity, Request $request): JsonResponse
    {
        $user = $this->ownUser($identity);

        $avatar = $request->files->get('avatar');
        if ($avatar === null) {
            throw FieldValidationException::single('avatar', 'No avatar file provided');
        }

        $this->userService->handleAvatarUpload($user, $avatar);

        return $this->json(UserView::of($user));
    }

    private function ownUser(ForwardedIdentity $identity): \App\Entity\User
    {
        return $this->userRepository->findByIdpId($identity->getUserId())
            ?? throw new NotFoundHttpException('Authenticated user has no local profile');
    }
}
