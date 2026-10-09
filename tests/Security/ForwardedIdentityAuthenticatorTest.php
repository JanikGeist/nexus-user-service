<?php

namespace App\Tests\Security;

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
        $this->authenticator = new ForwardedIdentityAuthenticator();
    }

    public function testSupportsRequestWithUserIdHeader(): void
    {
        $request = new Request();
        $request->headers->set('X-Auth-Request-User', 'abc-123');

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
        $request->headers->set('X-Auth-Request-User', 'idp-42');
        $request->headers->set('X-Auth-Request-Preferred-Username', 'alice');
        $request->headers->set('X-Auth-Request-Email', 'alice@example.com');
        $request->headers->set('X-Auth-Request-Groups', 'ROLE_USER,ROLE_ADMIN');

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
        $request->headers->set('X-Auth-Request-User', '');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Missing X-Auth-Request-User');

        $this->authenticator->authenticate($request);
    }

    public function testAuthenticateWithEmptyRolesStillWorks(): void
    {
        $request = new Request();
        $request->headers->set('X-Auth-Request-User', 'idp-99');
        $request->headers->set('X-Auth-Request-Email', 'test@example.com');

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

    public function testSystemRolesAreFilteredOut(): void
    {
        $request = new Request();
        $request->headers->set('X-Auth-Request-User', 'idp-1');
        $request->headers->set('X-Auth-Request-Groups', '["offline_access","default-roles-nexus","uma_authorization","ROLE_USER","ROLE_ADMIN"]');

        $user = $this->authenticator->authenticate($request)->getUser();

        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertNotContains('offline_access', $user->getRoles());
        self::assertNotContains('default-roles-nexus', $user->getRoles());
        self::assertNotContains('uma_authorization', $user->getRoles());
    }

    /** ROLE_SERVICE opens /internal and is reserved for delegation JWTs. */
    public function testRoleServiceCannotBeForwarded(): void
    {
        $request = new Request();
        $request->headers->set('X-Auth-Request-User', 'idp-1');
        $request->headers->set('X-Auth-Request-Groups', 'role:ROLE_SERVICE,role:ROLE_ADMIN');

        $user = $this->authenticator->authenticate($request)->getUser();

        self::assertNotContains('ROLE_SERVICE', $user->getRoles());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
    }

    public function testOauth2ProxyRolePrefixIsStripped(): void
    {
        $request = new Request();
        $request->headers->set('X-Auth-Request-User', 'idp-1');
        $request->headers->set('X-Auth-Request-Groups', 'role:ROLE_ADMIN,role:ROLE_USER,role:offline_access');

        $user = $this->authenticator->authenticate($request)->getUser();

        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertNotContains('role:ROLE_ADMIN', $user->getRoles());
        self::assertNotContains('offline_access', $user->getRoles());
    }

    public function testUsernameIsExposedOnIdentity(): void
    {
        $request = new Request();
        $request->headers->set('X-Auth-Request-User', 'idp-7');
        $request->headers->set('X-Auth-Request-Preferred-Username', 'alice');

        $user = $this->authenticator->authenticate($request)->getUser();

        self::assertInstanceOf(ForwardedIdentity::class, $user);
        self::assertSame('alice', $user->getUsername());
    }
}
