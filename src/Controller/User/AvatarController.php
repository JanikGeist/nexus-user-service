<?php

namespace App\Controller\User;

use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AvatarController extends AbstractController
{
    public function __construct(
        private UserRepository $userRepository,
        private string $avatarStoragePath,
    ) {}

    #[Route('/users/{id}/avatar', name: 'nexus_user_avatar', methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $user = $this->userRepository->find($id);
        if ($user === null || $user->getProfilePicture() === null) {
            return $this->json(['error' => 'not_found'], 404);
        }

        $path = $this->avatarStoragePath . '/' . $user->getProfilePicture();
        if (!file_exists($path)) {
            return $this->json(['error' => 'not_found'], 404);
        }

        return new BinaryFileResponse($path);
    }
}
