<?php

namespace App\Controller\Internal;

use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Internal endpoint for resolving all users that hold a given role.
 * Only callable by trusted services via DelegationJwtAuthenticator.
 */
final class UsersByRoleController extends AbstractController
{
    public function __construct(private UserRepository $userRepository) {}

    #[Route('/internal/users/by-role', name: 'nexus_user_internal_users_by_role', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $rolesParam = $request->query->getString('roles');
        $roleParam  = $request->query->getString('role');

        if ($rolesParam !== '') {
            $roles = array_values(array_filter(array_map('trim', explode(',', $rolesParam))));
        } elseif ($roleParam !== '') {
            $roles = [$roleParam];
        } else {
            throw new BadRequestHttpException('Query parameter "roles" or "role" is required');
        }

        $users = $this->userRepository->findByRoles($roles);

        return $this->json(array_map(
            static fn ($user) => [
                'id'       => (string) $user->getId(),
                'email'    => $user->getEmail(),
                'username' => $user->getUsername(),
            ],
            $users,
        ));
    }
}
