<?php

namespace App\Controller\User;

use App\Repository\ServiceEntryRepository;
use App\Repository\UserRepository;
use App\Security\ForwardedIdentity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class MeController extends AbstractController
{
    public function __construct(
        private UserRepository $userRepository,
        private ServiceEntryRepository $serviceEntryRepository,
    ) {}

    #[Route('/me', name: 'nexus_user_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] ForwardedIdentity $identity): JsonResponse
    {
        $user = $this->userRepository->findByIdpId($identity->getIdpId());

        $allowedEntries = $this->serviceEntryRepository->findAccessibleByRoles($identity->getRoles());

        return $this->json([
            'user' => $user ? [
                'id' => (string) $user->getId(),
                'idp_id' => $user->getIdpId(),
                'email' => $user->getEmail(),
                'username' => $user->getUsername(),
                'roles' => $user->getRoles(),
            ] : null,
            'services' => array_map(fn ($entry) => [
                'slug' => $entry->getSlug(),
                'label' => $entry->getLabel(),
            ], $allowedEntries),
        ]);
    }
}
