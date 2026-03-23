<?php

namespace App\Controller\User;

use App\Entity\Role;
use App\Repository\RoleRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class RoleController extends AbstractController
{
    public function __construct(
        private RoleRepository $roleRepository,
    ) {}

    #[Route('/roles', name: 'nexus_user_roles', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $roles = $this->roleRepository->findAll();

        return $this->json([
            'roles' => array_map(fn (Role $r) => [
                'id' => $r->getId(),
                'name' => $r->getName(),
                'description' => $r->getDescription(),
            ], $roles),
        ]);
    }
}
