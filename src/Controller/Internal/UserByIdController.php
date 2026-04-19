<?php

namespace App\Controller\Internal;

use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Internal endpoint for resolving a user ID to identity fields (email, username).
 * Only callable by trusted services via DelegationJwtAuthenticator.
 */
final class UserByIdController extends AbstractController
{
    public function __construct(private UserRepository $userRepository) {}

    #[Route('/internal/users/{id}', name: 'nexus_user_internal_user_by_id', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function __invoke(string $id): JsonResponse
    {
        $user = $this->userRepository->find($id);

        if ($user === null) {
            throw new NotFoundHttpException('User not found');
        }

        return $this->json([
            'id'       => (string) $user->getId(),
            'email'    => $user->getEmail(),
            'username' => $user->getUsername(),
        ]);
    }
}
