<?php

namespace App\Tests\Security;

use App\Security\ForwardedIdentity;
use PHPUnit\Framework\TestCase;

final class ForwardedIdentityTest extends TestCase
{
    public function testGettersReturnConstructorValues(): void
    {
        $identity = new ForwardedIdentity('user-uuid-123', 'alice', 'alice@example.com', ['ROLE_ADMIN']);

        self::assertSame('user-uuid-123', $identity->getUserId());
        self::assertSame('user-uuid-123', $identity->getUserIdentifier());
        self::assertSame('alice@example.com', $identity->getEmail());
    }

    public function testRoleUserAlwaysPresent(): void
    {
        $identity = new ForwardedIdentity('idp-1', 'bob', 'bob@example.com', ['ROLE_ADMIN']);

        self::assertContains('ROLE_USER', $identity->getRoles());
        self::assertContains('ROLE_ADMIN', $identity->getRoles());
    }

    public function testRoleUserNotDuplicated(): void
    {
        $identity = new ForwardedIdentity('idp-1', 'bob', 'bob@example.com', ['ROLE_USER', 'ROLE_ADMIN']);

        $roles = $identity->getRoles();
        self::assertCount(2, $roles);
    }

    public function testEmptyRolesGetRoleUser(): void
    {
        $identity = new ForwardedIdentity('idp-1', 'bob', 'bob@example.com', []);

        self::assertSame(['ROLE_USER'], $identity->getRoles());
    }

    public function testEraseCredentialsDoesNothing(): void
    {
        $identity = new ForwardedIdentity('idp-1', 'bob', 'bob@example.com', ['ROLE_USER']);
        $identity->eraseCredentials();

        self::assertSame('idp-1', $identity->getUserIdentifier());
    }
}
