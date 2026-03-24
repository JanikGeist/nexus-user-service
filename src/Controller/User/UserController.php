<?php

namespace App\Controller\User;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\UserService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class UserController extends AbstractController
{
    public function __construct(
        private UserRepository $userRepository,
        private UserService $userService,
    ) {}

    #[Route('/users', name: 'nexus_user_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $users = $this->userRepository->findAll();

        return $this->json([
            'users' => array_map(fn (User $u) => $this->serialize($u), $users),
        ]);
    }

    #[Route('/users', name: 'nexus_user_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        try {
            $user = $this->userService->createUser($request->toArray());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }

        return $this->json($this->serialize($user), 201);
    }

    #[Route('/users/{id}', name: 'nexus_user_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        $user = $this->userRepository->find($id);
        if ($user === null) {
            return $this->json(['error' => 'not_found'], 404);
        }

        return $this->json($this->serialize($user));
    }

    #[Route('/users/{id}', name: 'nexus_user_update', methods: ['PUT'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $user = $this->userRepository->find($id);
        if ($user === null) {
            return $this->json(['error' => 'not_found'], 404);
        }

        try {
            $this->userService->updateUser($user, $request->toArray());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }

        return $this->json($this->serialize($user));
    }

    #[Route('/users/{id}', name: 'nexus_user_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $user = $this->userRepository->find($id);
        if ($user === null) {
            return $this->json(['error' => 'not_found'], 404);
        }

        try {
            $this->userService->deleteUser($user);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], 502);
        }

        return $this->json(null, 204);
    }

    private function serialize(User $user): array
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
            'created_at' => $user->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updated_at' => $user->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
