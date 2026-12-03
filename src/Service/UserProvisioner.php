<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Find-or-create of the local user record for a Keycloak-authenticated identity.
 *
 * Provisioning happens lazily on the first authenticated GET /me — the frontend
 * always calls it right after login, which makes it the natural replacement for
 * the provision call nexus-auth used to make during the login flow.
 */
final class UserProvisioner
{
    public function __construct(
        private UserRepository $userRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    public function findOrCreate(string $idpId, string $username, string $email): User
    {
        $user = $this->userRepository->findByIdpId($idpId);
        if ($user !== null) {
            return $user;
        }

        $user = (new User())
            ->setIdpId($idpId)
            ->setEmail($email)
            ->setUsername($username)
            ->setRoles([]);

        try {
            $this->entityManager->persist($user);
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            // Concurrent first-login request won the race — use its record.
            $existing = $this->userRepository->findByIdpId($idpId);
            if ($existing !== null) {
                return $existing;
            }

            // Without one, another account already holds the username or the
            // email (usernames are unique ignoring case and accents), e.g. a
            // user re-created in Keycloak whose old local record is still
            // there. Answer 409 instead of a 500; an admin has to rename or
            // remove the stale record.
            throw new ConflictHttpException('Another account already uses this username or email', $e);
        }

        return $user;
    }
}
