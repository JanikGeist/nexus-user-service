<?php

namespace App\Contract;

interface IdentityProviderInterface
{
    /**
     * Create a user in the identity provider.
     * Returns the provider-assigned user ID (becomes idpId on the User entity).
     */
    public function createUser(IdpCreateUserRequest $request): string;

    /**
     * Update mutable attributes of an existing user.
     */
    public function updateUser(string $idpId, IdpUpdateUserRequest $request): void;

    /**
     * Hard-delete a user from the identity provider.
     */
    public function deleteUser(string $idpId): void;

    /**
     * Replace the user's application role assignments with the given set.
     * Only manages roles with the ROLE_* prefix; system roles are untouched.
     *
     * @param string[] $roleNames e.g. ['ROLE_USER', 'ROLE_ADMIN']
     */
    public function syncRoles(string $idpId, array $roleNames): void;

    /**
     * List all application roles (ROLE_* prefix) defined in the identity provider.
     *
     * @return array<array{id: string, name: string, description: string|null}>
     */
    public function listRoles(): array;

    /**
     * Create a new application role in the identity provider.
     */
    public function createRole(string $name, ?string $description): void;

    /**
     * Delete an application role from the identity provider.
     */
    public function deleteRole(string $name): void;
}
