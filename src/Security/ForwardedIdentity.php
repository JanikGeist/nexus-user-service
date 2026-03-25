<?php

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Represents the user identity as forwarded by Traefik via X-User-* headers.
 * This is the Symfony Security user for all Traefik-authenticated requests.
 */
final class ForwardedIdentity implements UserInterface
{
    /**
     * @param string[] $roles
     */
    public function __construct(
        private string $idpId,
        private string $username,
        private string $email,
        private array $roles,
    ) {}

    public function getIdpId(): string
    {
        return $this->idpId;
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
        return $this->idpId;
    }
}
