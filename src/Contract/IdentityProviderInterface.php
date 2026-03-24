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
}
