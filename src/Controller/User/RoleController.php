<?php

namespace App\Controller\User;

use App\Contract\IdentityProviderInterface;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class RoleController extends AbstractController
{
    public function __construct(
        private IdentityProviderInterface $idp,
        private UserRepository $userRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    #[Route('/roles', name: 'nexus_user_roles', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json(['roles' => $this->idp->listRoles()]);
    }

    #[Route('/roles', name: 'nexus_user_role_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = $request->toArray();

        if (empty($data['name'])) {
            throw new BadRequestHttpException('Field "name" is required');
        }
        if (!str_starts_with($data['name'], 'ROLE_')) {
            throw new BadRequestHttpException('Role name must start with ROLE_');
        }

        $this->idp->createRole($data['name'], $data['description'] ?? null);

        return $this->json([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
        ], Response::HTTP_CREATED);
    }

    #[Route('/roles/{name}', name: 'nexus_user_role_delete', methods: ['DELETE'])]
    public function delete(string $name): JsonResponse
    {
        $this->idp->deleteRole($name);

        foreach ($this->userRepository->findByRole($name) as $user) {
            $user->setRoles(array_values(array_filter(
                $user->getRoles(),
                fn (string $r) => $r !== $name,
            )));
        }
        $this->entityManager->flush();

        return $this->json(null, Response::HTTP_NO_CONTENT);
    }
}
