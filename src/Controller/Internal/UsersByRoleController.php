<?php

namespace App\Controller\Internal;

use App\Entity\Role;
use App\Repository\RoleRepository;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Internal endpoint for resolving all users that hold a given role.
 * Only callable by trusted services via DelegationJwtAuthenticator.
 *
 * A user holds a role when it is stored on their record or reachable through
 * the role hierarchy (ROLE_ADMIN includes ROLE_USER), so asking for ROLE_USER
 * also returns users stored with only ROLE_ADMIN. Callers pass the role as-is;
 * the hierarchy has a single owner here.
 *
 * The returned `id` is the Keycloak sub (idp_id), the canonical user ID every
 * service stores, like the other /internal/users endpoints.
 */
final class UsersByRoleController extends AbstractController
{
    public function __construct(
        private UserRepository $userRepository,
        private RoleRepository $roleRepository,
        private RoleHierarchyInterface $roleHierarchy,
    ) {}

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

        $users = $this->userRepository->findByRoles($this->rolesIncluding($roles));

        return $this->json(array_map(
            static fn ($user) => [
                'id'       => $user->getIdpId(),
                'email'    => $user->getEmail(),
                'username' => $user->getUsername(),
            ],
            $users,
        ));
    }

    /**
     * Every known role whose reachable roles include at least one of $roles —
     * the hierarchy applied in reverse. The requested roles are always part of it.
     *
     * @param  string[] $roles
     * @return string[]
     */
    private function rolesIncluding(array $roles): array
    {
        $candidates = array_unique([
            ...$roles,
            ...array_map(static fn (Role $role) => $role->getName(), $this->roleRepository->findAll()),
        ]);

        return array_values(array_filter(
            $candidates,
            fn (string $candidate) => array_intersect($this->roleHierarchy->getReachableRoleNames([$candidate]), $roles) !== [],
        ));
    }
}
