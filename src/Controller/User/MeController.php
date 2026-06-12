<?php

namespace App\Controller\User;

use App\Repository\ServiceEntryRepository;
use App\Repository\UserRepository;
use App\Security\ForwardedIdentity;
use App\Service\UserProvisioner;
use App\Service\UserService;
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

        $allowedEntries = $this->serviceEntryRepository->findAccessibleByRoles($identity->getExplicitRoles());

        return $this->json([
            'user' => $this->serializeUser($user),
            'services' => array_map(fn ($entry) => [
                'slug' => $entry->getSlug(),
                'label' => $entry->getLabel(),
                'health_url' => $entry->getHealthUrl(),
                'url' => $entry->getUrl(),
            ], $allowedEntries),
        ]);
    }

    #[Route('/me', name: 'nexus_user_me_update', methods: ['PUT'])]
    public function update(#[CurrentUser] ForwardedIdentity $identity, Request $request): JsonResponse
    {
        $user = $this->userRepository->findByIdpId($identity->getUserId());
        if ($user === null) {
            throw new NotFoundHttpException('Authenticated user has no local profile');
        }

        $this->userService->selfUpdate($user, $request->toArray(), null);

        return $this->json(['user' => $this->serializeUser($user)]);
    }

    #[Route('/me/avatar', name: 'nexus_user_me_avatar_upload', methods: ['POST'])]
    public function uploadAvatar(#[CurrentUser] ForwardedIdentity $identity, Request $request): JsonResponse
    {
        $user = $this->userRepository->findByIdpId($identity->getUserId());
        if ($user === null) {
            throw new NotFoundHttpException('Authenticated user has no local profile');
        }

        $avatar = $request->files->get('avatar');
        if ($avatar === null) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('No avatar file provided');
        }

        $this->userService->handleAvatarUpload($user, $avatar);

        return $this->json(['user' => $this->serializeUser($user)]);
    }

    private function serializeUser(\App\Entity\User $user): array
    {
        return [
            'id' => (string) $user->getId(),
            'idp_id' => $user->getIdpId(),
            'email' => $user->getEmail(),
            'username' => $user->getUsername(),
            'first_name' => $user->getFirstName(),
            'last_name' => $user->getLastName(),
            'age' => $user->getAge(),
            'avatar_url' => $user->getProfilePicture() !== null
                ? '/users/' . $user->getId() . '/avatar'
                : null,
            'roles' => $user->getRoles(),
        ];
    }
}
