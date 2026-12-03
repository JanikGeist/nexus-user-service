<?php

declare(strict_types=1);

namespace App\View;

use App\Entity\User;

/** The one JSON shape of a user (camelCase, bare), for /me and the admin API alike. */
final class UserView
{
    /** @return array<string, mixed> */
    public static function of(User $user): array
    {
        return [
            'id' => (string) $user->getId(),
            'idpId' => $user->getIdpId(),
            'email' => $user->getEmail(),
            'username' => $user->getUsername(),
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'age' => $user->getAge(),
            'avatarUrl' => $user->getProfilePicture() !== null
                ? '/users/' . $user->getId() . '/avatar?v=' . $user->getAvatarVersion()
                : null,
            'roles' => $user->getRoles(),
            'createdAt' => self::utc($user->getCreatedAt()),
            'updatedAt' => self::utc($user->getUpdatedAt()),
        ];
    }

    /** ISO 8601 in UTC with `Z`, per the guidelines. */
    public static function utc(\DateTimeInterface $at): string
    {
        return \DateTimeImmutable::createFromInterface($at)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }
}
