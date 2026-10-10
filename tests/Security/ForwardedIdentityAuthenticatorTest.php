<?php

namespace App\Tests\Security;

use App\Security\AccessTokenVerifier;
use App\Security\ForwardedIdentity;
use App\Security\ForwardedIdentityAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class ForwardedIdentityAuthenticatorTest extends TestCase
{
    private static TestOidc $oidc;
    private ForwardedIdentityAuthenticator $authenticator;

    public static function setUpBeforeClass(): void
    {
        self::$oidc = new TestOidc();
    }

    protected function setUp(): void
    {
        $this->authenticator = new ForwardedIdentityAuthenticator(
            new AccessTokenVerifier(self::$oidc, TestOidc::ISSUER, TestOidc::AUDIENCE),
        );
    }

    private function request(array $headers): Request
    {
        $request = new Request();
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    public function testSupportsRequestWithToken(): void
    {
        self::assertTrue($this->authenticator->supports($this->request(['X-Auth-Request-Access-Token' => 'x'])));
    }

    public function testSupportsIdentityHeadersAloneSoTheyAreRefused(): void
    {
        self::assertTrue($this->authenticator->supports($this->request(['X-Auth-Request-User' => 'abc-123'])));
    }

    public function testDoesNotSupportAnonymousRequest(): void
    {
        self::assertFalse($this->authenticator->supports(new Request()));
    }

    public function testForgedIdentityHeadersWithoutTokenAreRefused(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Missing access token');

        $this->authenticator->authenticate($this->request([
            'X-Auth-Request-User' => 'idp-42',
            'X-Auth-Request-Groups' => 'role:ROLE_ADMIN',
        ]));
    }

    public function testAuthenticateTakesTheIdentityFromTheToken(): void
    {
        $passport = $this->authenticator->authenticate($this->request([
            'X-Auth-Request-Access-Token' => self::$oidc->token('idp-42', ['ROLE_USER', 'ROLE_ADMIN']),
            'X-Auth-Request-User' => 'idp-42',
        ]));
        $user = $passport->getUser();

        self::assertInstanceOf(ForwardedIdentity::class, $user);
        self::assertSame('idp-42', $user->getUserIdentifier());
        self::assertSame('idp-42@example.test', $user->getEmail());
        self::assertSame('idp-42', $user->getUsername());
        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
    }

    public function testRolesComeFromTheTokenNotTheGroupsHeader(): void
    {
        $user = $this->authenticator->authenticate($this->request([
            'X-Auth-Request-Access-Token' => self::$oidc->token('idp-42', ['ROLE_USER']),
            'X-Auth-Request-Groups' => 'role:ROLE_ADMIN',
        ]))->getUser();

        self::assertNotContains('ROLE_ADMIN', $user->getRoles());
    }

    public function testIdentityHeaderNamingSomeoneElseIsRefused(): void
    {
        $this->expectException(AuthenticationException::class);

        $this->authenticator->authenticate($this->request([
            'X-Auth-Request-Access-Token' => self::$oidc->token('idp-42'),
            'X-Auth-Request-User' => 'idp-99',
        ]));
    }

    public static function invalidClaims(): iterable
    {
        yield 'another audience' => [['aud' => 'oauth2-proxy']];
        yield 'another issuer' => [['iss' => 'http://evil.test/realms/nexus']];
        yield 'expired' => [['exp' => time() - 120]];
        yield 'an ID token' => [['typ' => 'ID']];
    }

    #[DataProvider('invalidClaims')]
    public function testInvalidTokenIsRefused(array $claims): void
    {
        $this->expectException(AuthenticationException::class);

        $this->authenticator->authenticate($this->request([
            'X-Auth-Request-Access-Token' => self::$oidc->token('idp-42', ['ROLE_USER'], $claims),
        ]));
    }

    public function testTokenFromAnotherKeyIsRefused(): void
    {
        $this->expectException(AuthenticationException::class);

        $this->authenticator->authenticate($this->request([
            'X-Auth-Request-Access-Token' => (new TestOidc())->token('idp-42'),
        ]));
    }

    public function testSystemRolesAndRoleServiceAreFilteredOut(): void
    {
        $user = $this->authenticator->authenticate($this->request([
            'X-Auth-Request-Access-Token' => self::$oidc->token(
                'idp-42',
                ['ROLE_USER', 'offline_access', 'default-roles-nexus', 'ROLE_SERVICE'],
            ),
        ]))->getUser();

        self::assertSame(['ROLE_USER'], $user->getRoles());
    }

    public function testOnAuthenticationFailureReturns401(): void
    {
        $response = $this->authenticator->onAuthenticationFailure(
            new Request(),
            new AuthenticationException('Missing access token'),
        );

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testOnAuthenticationSuccessReturnsNull(): void
    {
        $token = $this->createStub(\Symfony\Component\Security\Core\Authentication\Token\TokenInterface::class);

        self::assertNull($this->authenticator->onAuthenticationSuccess(new Request(), $token, 'main'));
    }
}
