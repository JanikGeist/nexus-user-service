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
 *
 * The {id} is the Keycloak sub (idp_id) — the canonical user ID every service
 * stores (from X-Auth-Request-User), not nexus-user's internal primary key.
 * Resolution and the returned `id` are therefore keyed on idp_id so callers get
 * back the same identifier they passed in.
 */
final class UserByIdController extends AbstractController
{
    public function __construct(private UserRepository $userRepository) {}

    #[Route('/internal/users/{id}', name: 'nexus_user_internal_user_by_id', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function __invoke(string $id): JsonResponse
    {
        $user = $this->userRepository->findByIdpId($id);

        if ($user === null) {
            throw new NotFoundHttpException('User not found');
        }

        return $this->json([
            'id'       => $user->getIdpId(),
            'email'    => $user->getEmail(),
            'username' => $user->getUsername(),
        ]);
    }
}
