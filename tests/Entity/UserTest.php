<?php

namespace App\Tests\Entity;

use App\Entity\User;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    public function testNewUserHasTimestamps(): void
    {
        $user = new User();

        self::assertInstanceOf(\DateTimeImmutable::class, $user->getCreatedAt());
        self::assertInstanceOf(\DateTimeImmutable::class, $user->getUpdatedAt());
    }

    public function testSettersAndGetters(): void
    {
        $user = new User();
        $user->setIdpId('keycloak-abc');
        $user->setEmail('alice@example.com');
        $user->setUsername('alice');
        $user->setRoles(['ROLE_USER', 'ROLE_ADMIN']);

        self::assertSame('keycloak-abc', $user->getIdpId());
        self::assertSame('alice@example.com', $user->getEmail());
        self::assertSame('alice', $user->getUsername());
        self::assertSame(['ROLE_USER', 'ROLE_ADMIN'], $user->getRoles());
    }

    public function testIdIsNullBeforePersistence(): void
    {
        $user = new User();
        self::assertNull($user->getId());
    }

    public function testUpdatedAtCanBeSet(): void
    {
        $user = new User();
        $newTime = new \DateTimeImmutable('2026-06-15 10:00:00');
        $user->setUpdatedAt($newTime);

        self::assertSame($newTime, $user->getUpdatedAt());
    }

    public function testProfileFieldsAreNullByDefault(): void
    {
        $user = new User();

        self::assertNull($user->getFirstName());
        self::assertNull($user->getLastName());
        self::assertNull($user->getAge());
        self::assertNull($user->getProfilePicture());
    }

    public function testProfileFieldSettersAndGetters(): void
    {
        $user = new User();
        $user->setFirstName('Alice');
        $user->setLastName('Smith');
        $user->setAge(30);
        $user->setProfilePicture('abc123.jpg');

        self::assertSame('Alice', $user->getFirstName());
        self::assertSame('Smith', $user->getLastName());
        self::assertSame(30, $user->getAge());
        self::assertSame('abc123.jpg', $user->getProfilePicture());
    }

    public function testProfileFieldsAcceptNull(): void
    {
        $user = new User();
        $user->setFirstName('Alice');
        $user->setFirstName(null);

        self::assertNull($user->getFirstName());
    }
}
