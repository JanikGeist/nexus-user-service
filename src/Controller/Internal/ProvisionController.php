<?php

namespace App\Controller\Internal;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Internal endpoint called by nexus-auth during login/refresh to provision
 * (find-or-create) the local user record for a Keycloak-authenticated user.
 *
 * Protected by DelegationJwtAuthenticator — only nexus-auth may call this.
 */
final class ProvisionController extends AbstractController
{
    public function __construct(
        private UserRepository $userRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    #[Route('/internal/provision', name: 'nexus_user_internal_provision', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->toArray();

        $idpId = $data['idp_id'] ?? '';
        $email = $data['email'] ?? '';
        $username = $data['username'] ?? '';

        if ($idpId === '' || $email === '' || $username === '') {
            throw new BadRequestHttpException('Fields "idp_id", "email", and "username" are required');
        }

        $user = $this->userRepository->findByIdpId($idpId);

        if ($user === null) {
            $user = (new User())
                ->setIdpId($idpId)
                ->setEmail($email)
                ->setUsername($username)
                ->setRoles([]);

            $this->entityManager->persist($user);
            $this->entityManager->flush();
        }

        return $this->json(['id' => (string) $user->getId()]);
    }
}
