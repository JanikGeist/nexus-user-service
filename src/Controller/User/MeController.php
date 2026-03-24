<?php

namespace App\Controller\User;

use App\Repository\ServiceEntryRepository;
use App\Repository\UserRepository;
use App\Security\ForwardedIdentity;
use App\Service\UserService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MeController extends AbstractController
{
    public function __construct(
        private UserRepository $userRepository,
        private ServiceEntryRepository $serviceEntryRepository,
        private UserService $userService,
    ) {}

    #[Route('/me', name: 'nexus_user_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] ForwardedIdentity $identity): JsonResponse
    {
        $user = $this->userRepository->findByIdpId($identity->getIdpId());

        $allowedEntries = $this->serviceEntryRepository->findAccessibleByRoles($identity->getRoles());

        return $this->json([
            'user' => $user ? $this->serializeUser($user) : null,
            'services' => array_map(fn ($entry) => [
                'slug' => $entry->getSlug(),
                'label' => $entry->getLabel(),
            ], $allowedEntries),
        ]);
    }

    #[Route('/me', name: 'nexus_user_me_update', methods: ['PUT'])]
    public function update(#[CurrentUser] ForwardedIdentity $identity, Request $request): JsonResponse
    {
        $user = $this->userRepository->findByIdpId($identity->getIdpId());
        if ($user === null) {
            return $this->json(['error' => 'not_found'], 404);
        }

        try {
            $this->userService->selfUpdate(
                $user,
                $request->request->all(),
                $request->files->get('avatar'),
            );
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }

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
