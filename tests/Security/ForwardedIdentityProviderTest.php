<?php

namespace App\Tests\Security;

use App\Security\ForwardedIdentity;
use App\Security\ForwardedIdentityProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ForwardedIdentityProviderTest extends TestCase
{
    private ForwardedIdentityProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new ForwardedIdentityProvider();
    }

    public function testSupportsForwardedIdentityClass(): void
    {
        self::assertTrue($this->provider->supportsClass(ForwardedIdentity::class));
    }

    public function testDoesNotSupportOtherClasses(): void
    {
        self::assertFalse($this->provider->supportsClass(InMemoryUser::class));
    }

    public function testRefreshUserReturnsForwardedIdentity(): void
    {
        $identity = new ForwardedIdentity('idp-1', 'alice', 'alice@example.com', ['ROLE_USER']);

        self::assertSame($identity, $this->provider->refreshUser($identity));
    }

    public function testRefreshUserThrowsForOtherTypes(): void
    {
        $user = new InMemoryUser('test', null);

        $this->expectException(UnsupportedUserException::class);
        $this->provider->refreshUser($user);
    }

    public function testLoadUserByIdentifierThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->provider->loadUserByIdentifier('anything');
    }
}
