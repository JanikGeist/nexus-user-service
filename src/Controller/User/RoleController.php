<?php

namespace App\Controller\User;

use App\Contract\IdentityProviderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Read-only view of the realm roles. Roles are created and deleted in the
 * Keycloak admin console: the nexus-user-admin service account deliberately
 * lacks manage-realm, which creating realm roles would need.
 */
#[IsGranted('ROLE_ADMIN')]
final class RoleController extends AbstractController
{
    public function __construct(
        private IdentityProviderInterface $idp,
    ) {}

    #[Route('/roles', name: 'nexus_user_roles', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json(['roles' => $this->idp->listRoles()]);
    }
}
