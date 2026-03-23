<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Stateless user provider — the ForwardedIdentity is created by the authenticator,
 * not loaded from a database. This provider simply passes through the user object.
 */
final class ForwardedIdentityProvider implements UserProviderInterface
{
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof ForwardedIdentity) {
            throw new UnsupportedUserException();
        }

        return $user;
    }

    public function supportsClass(string $class): bool
    {
        return $class === ForwardedIdentity::class;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        throw new \LogicException('ForwardedIdentity users are created by the authenticator, not loaded by identifier.');
    }
}
