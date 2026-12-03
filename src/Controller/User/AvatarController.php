<?php

namespace App\Controller\User;

use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AvatarController extends AbstractController
{
    /** A year: the versioned URL changes with every upload, so its bytes never do. */
    private const IMMUTABLE_MAX_AGE = 31536000;

    public function __construct(
        private UserRepository $userRepository,
        private string $avatarStoragePath,
    ) {}

    #[Route('/users/{id}/avatar', name: 'nexus_user_avatar', methods: ['GET'])]
    public function __invoke(string $id, Request $request): Response
    {
        $user = $this->userRepository->find($id);
        if ($user === null || $user->getProfilePicture() === null) {
            throw $this->createNotFoundException('Avatar not found');
        }

        $path = $this->avatarStoragePath . '/' . $user->getProfilePicture();
        if (!file_exists($path)) {
            throw $this->createNotFoundException('Avatar not found');
        }

        $response = new BinaryFileResponse($path, autoEtag: true, autoLastModified: true);

        // Only the current version (the URL in avatarUrl) is cached for good. An
        // unversioned or outdated URL is revalidated every time (ETag), so it
        // can never pin an old image. Private: the image is behind the login.
        if ($request->query->get('v') === $user->getAvatarVersion()) {
            $response->setPrivate();
            $response->setMaxAge(self::IMMUTABLE_MAX_AGE);
            $response->setImmutable();
        } else {
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-cache');
        }

        $response->isNotModified($request);

        return $response;
    }
}
