<?php

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Represents the user identity as forwarded by Traefik via X-Auth-Request-* headers.
 * This is the Symfony Security user for all Traefik-authenticated requests.
 *
 * getUserId() returns the Keycloak sub (UUID) — the canonical user ID across all
 * services. Use UserRepository::findByIdpId() to look up the local user record.
 */
final class ForwardedIdentity implements UserInterface
{
    /**
     * @param string[] $roles
     */
    public function __construct(
        private string $userId,
        private string $username,
        private string $email,
        private array $roles,
    ) {}

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        $roles = $this->roles;
        if (!in_array('ROLE_USER', $roles, true)) {
            $roles[] = 'ROLE_USER';
        }

        return array_unique($roles);
    }

    /**
     * Returns only the roles explicitly present in the JWT/headers,
     * without the synthetic ROLE_USER injected by getRoles().
     *
     * Use this for application-level access checks (e.g. service entry filtering).
     *
     * @return string[]
     */
    public function getExplicitRoles(): array
    {
        return $this->roles;
    }

    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return $this->userId;
    }
}
