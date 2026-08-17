<?php

namespace App\Controller\Internal;

use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Internal endpoint for resolving a username to a user ID.
 * Only callable by trusted services via DelegationJwtAuthenticator.
 * Never exposed to regular users — prevents username enumeration.
 *
 * The returned id is the Keycloak sub (idp_id), which is the canonical user
 * identifier across the platform — it is what Traefik injects as
 * X-Auth-Request-User and what every service stores as ownerUserId/userId.
 * The local Doctrine row id is an implementation detail of this service and
 * must never leave it.
 */
final class UserLookupController extends AbstractController
{
    public function __construct(private UserRepository $userRepository) {}

    #[Route('/internal/users/lookup', name: 'nexus_user_internal_user_lookup', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $username = $request->query->getString('username');

        if ($username === '') {
            throw new BadRequestHttpException('Query parameter "username" is required');
        }

        $user = $this->userRepository->findByUsername($username);

        if ($user === null) {
            throw new NotFoundHttpException('User not found');
        }

        return $this->json([
            'id' => $user->getIdpId(),
            'username' => $user->getUsername(),
        ]);
    }
}
