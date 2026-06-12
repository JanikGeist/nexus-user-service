<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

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
        } catch (UniqueConstraintViolationException) {
            // Concurrent first-login request won the race — use its record.
            return $this->userRepository->findByIdpId($idpId)
                ?? throw new \RuntimeException('User provisioning race lost but record not found');
        }

        return $user;
    }
}
