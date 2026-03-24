<?php

namespace App\Controller\User;

use App\Contract\IdentityProviderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class RolesController extends AbstractController
{
    public function __construct(private IdentityProviderInterface $idp) {}

    #[Route('/roles', name: 'nexus_user_roles_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json(['roles' => $this->idp->listRoles()]);
    }
}
