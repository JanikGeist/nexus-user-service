<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\AccessTokenVerifier;
use App\Security\ForwardedIdentity;
use App\Security\ServiceTokenAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class ServiceTokenAuthenticatorTest extends TestCase
{
    private static TestOidc $oidc;

    public static function setUpBeforeClass(): void
    {
        self::$oidc = new TestOidc();
    }

    private function authenticator(string $allowedCallers = 'nexus-sharing'): ServiceTokenAuthenticator
    {
        return new ServiceTokenAuthenticator(
            new AccessTokenVerifier(self::$oidc, TestOidc::ISSUER, TestOidc::AUDIENCE),
            $allowedCallers,
        );
    }

    private function request(string $token): Request
    {
        return new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
    }

    public function testAnEmptyAllowListFailsAtBoot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->authenticator(' , ');
    }

    public function testLeavesBrowserRequestsToForwardedIdentityAuthenticator(): void
    {
        $request = $this->request('x');
        $request->headers->set('X-Auth-Request-Access-Token', 'y');
        self::assertFalse($this->authenticator()->supports($request));
        self::assertTrue($this->authenticator()->supports($this->request('x')));
    }

    public function testTheCallersOwnTokenIsTheServiceWithRoleServiceOnly(): void
    {
        $passport = $this->authenticator()->authenticate($this->request(self::$oidc->serviceToken('nexus-sharing')));
        $user = $passport->getUser();
        self::assertInstanceOf(ForwardedIdentity::class, $user);

        self::assertSame('service:nexus-sharing', $user->getUserIdentifier());
        self::assertSame(['ROLE_SERVICE'], $user->getExplicitRoles());
    }

    public function testAnExchangedTokenNamesTheUser(): void
    {
        $passport = $this->authenticator()->authenticate(
            $this->request(self::$oidc->serviceToken('nexus-sharing', userId: 'b49d0a46-f43a-4939-9772-97f8dca33ae2')),
        );

        $user = $passport->getUser();
        self::assertInstanceOf(ForwardedIdentity::class, $user);
        self::assertSame('b49d0a46-f43a-4939-9772-97f8dca33ae2', $user->getUserIdentifier());
        self::assertSame(['ROLE_SERVICE'], $user->getExplicitRoles());
    }

    public function testRolesInTheTokenAreIgnored(): void
    {
        $passport = $this->authenticator()->authenticate($this->request(
            self::$oidc->serviceToken('nexus-sharing', claims: ['realm_access' => ['roles' => ['ROLE_ADMIN']]]),
        ));

        $user = $passport->getUser();
        self::assertInstanceOf(ForwardedIdentity::class, $user);
        self::assertSame(['ROLE_SERVICE'], $user->getExplicitRoles());
    }

    public function testATokenWithoutAzpIsRefused(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->authenticator()->authenticate($this->request(self::$oidc->serviceToken('nexus-sharing', claims: ['azp' => null])));
    }
}
