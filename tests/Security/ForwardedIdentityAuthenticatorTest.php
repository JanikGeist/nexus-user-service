<?php

namespace App\Tests\Security;

use App\Repository\UserRepository;
use App\Security\ForwardedIdentity;
use App\Security\ForwardedIdentityAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class ForwardedIdentityAuthenticatorTest extends TestCase
{
    private ForwardedIdentityAuthenticator $authenticator;

    protected function setUp(): void
    {
        // Stub returns null by default — simulates user not in local DB, falls back to JWT roles
        $this->authenticator = new ForwardedIdentityAuthenticator(
            $this->createStub(UserRepository::class),
        );
    }

    public function testSupportsRequestWithUserIdHeader(): void
    {
        $request = new Request();
        $request->headers->set('X-User-Id', 'abc-123');

        self::assertTrue($this->authenticator->supports($request));
    }

    public function testDoesNotSupportRequestWithoutUserIdHeader(): void
    {
        $request = new Request();

        self::assertFalse($this->authenticator->supports($request));
    }

    public function testAuthenticateCreatesForwardedIdentity(): void
    {
        $request = new Request();
        $request->headers->set('X-User-Id', 'idp-42');
        $request->headers->set('X-User-Username', 'alice');
        $request->headers->set('X-User-Email', 'alice@example.com');
        $request->headers->set('X-User-Roles', 'ROLE_USER,ROLE_ADMIN');

        $passport = $this->authenticator->authenticate($request);
        $user = $passport->getUser();

        self::assertInstanceOf(ForwardedIdentity::class, $user);
        self::assertSame('idp-42', $user->getUserIdentifier());
        self::assertSame('alice@example.com', $user->getEmail());
        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
    }

    public function testAuthenticateWithEmptyIdThrows(): void
    {
        $request = new Request();
        $request->headers->set('X-User-Id', '');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Missing X-User-Id');

        $this->authenticator->authenticate($request);
    }

    public function testAuthenticateWithEmptyRolesStillWorks(): void
    {
        $request = new Request();
        $request->headers->set('X-User-Id', 'idp-99');
        $request->headers->set('X-User-Email', 'test@example.com');

        $passport = $this->authenticator->authenticate($request);
        $user = $passport->getUser();

        self::assertSame(['ROLE_USER'], $user->getRoles());
    }

    public function testOnAuthenticationFailureReturns401(): void
    {
        $request = new Request();
        $exception = new AuthenticationException('test error');

        $response = $this->authenticator->onAuthenticationFailure($request, $exception);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testOnAuthenticationSuccessReturnsNull(): void
    {
        $request = new Request();
        $token = $this->createStub(\Symfony\Component\Security\Core\Authentication\Token\TokenInterface::class);

        self::assertNull($this->authenticator->onAuthenticationSuccess($request, $token, 'main'));
    }

    public function testDbRolesOverrideJwtRolesWhenUserExists(): void
    {
        $localUser = (new \App\Entity\User())->setRoles(['ROLE_USER']);

        $repo = $this->createStub(UserRepository::class);
        $repo->method('findByIdpId')->willReturn($localUser);

        $authenticator = new ForwardedIdentityAuthenticator($repo);

        $request = new Request();
        $request->headers->set('X-User-Id', 'idp-1');
        $request->headers->set('X-User-Roles', '["ROLE_USER","ROLE_ADMIN"]'); // JWT claims admin

        $user = $authenticator->authenticate($request)->getUser();

        // DB says ROLE_USER only — JWT ROLE_ADMIN must be ignored
        self::assertSame(['ROLE_USER'], $user->getRoles());
    }

    public function testSystemRolesAreFilteredOut(): void
    {
        $request = new Request();
        $request->headers->set('X-User-Id', 'idp-1');
        $request->headers->set('X-User-Roles', '["offline_access","default-roles-nexus","uma_authorization","ROLE_USER","ROLE_ADMIN"]');

        $user = $this->authenticator->authenticate($request)->getUser();

        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertNotContains('offline_access', $user->getRoles());
        self::assertNotContains('default-roles-nexus', $user->getRoles());
        self::assertNotContains('uma_authorization', $user->getRoles());
    }
}
