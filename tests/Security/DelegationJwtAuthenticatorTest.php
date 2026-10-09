<?php

namespace App\Tests\Security;

use App\Security\DelegationJwtAuthenticator;
use App\Security\ForwardedIdentity;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class DelegationJwtAuthenticatorTest extends TestCase
{
    private const SECRET = 'test-secret-key-for-delegation-jwt';

    private Configuration $jwtConfig;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        $this->jwtConfig = Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText(self::SECRET),
        );

        $this->clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-01-01 12:00:00', new \DateTimeZone('UTC'));
            }
        };
    }

    private function createAuthenticator(string $allowedCallers = ''): DelegationJwtAuthenticator
    {
        return new DelegationJwtAuthenticator(
            signingKey: self::SECRET,
            issuer: 'http://auth.localhost',
            leewaySeconds: 30,
            clock: $this->clock,
            allowedCallers: $allowedCallers,
        );
    }

    private function mintToken(string $sub, string $email, array $roles, string $caller, int $ttl = 60): string
    {
        $now = $this->clock->now();

        $builder = $this->jwtConfig->builder()
            ->issuedAt($now)
            ->expiresAt($now->modify("+{$ttl} seconds"))
            ->relatedTo($sub)
            ->withClaim('email', $email)
            ->withClaim('roles', $roles)
            ->withClaim('caller', $caller);

        return $builder->getToken($this->jwtConfig->signer(), $this->jwtConfig->signingKey())->toString();
    }

    public function testSupportsBearerTokenWithoutUserIdHeader(): void
    {
        $auth = $this->createAuthenticator();
        $request = new Request();
        $request->headers->set('Authorization', 'Bearer some-token');

        self::assertTrue($auth->supports($request));
    }

    public function testDoesNotSupportBearerWithUserIdHeader(): void
    {
        $auth = $this->createAuthenticator();
        $request = new Request();
        $request->headers->set('Authorization', 'Bearer some-token');
        $request->headers->set('X-Auth-Request-User', 'idp-1');

        self::assertFalse($auth->supports($request));
    }

    public function testDoesNotSupportMissingAuthorization(): void
    {
        $auth = $this->createAuthenticator();
        $request = new Request();

        self::assertFalse($auth->supports($request));
    }

    public function testAuthenticateValidToken(): void
    {
        $auth = $this->createAuthenticator();
        $token = $this->mintToken('user-42', 'alice@example.com', ['ROLE_USER'], 'nexus-auth');

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);

        $passport = $auth->authenticate($request);
        $user = $passport->getUser();

        self::assertInstanceOf(ForwardedIdentity::class, $user);
        self::assertSame('user-42', $user->getUserIdentifier());
        self::assertSame('alice@example.com', $user->getEmail());
        self::assertContains('ROLE_USER', $user->getRoles());
    }

    /** security.yaml requires ROLE_SERVICE on /internal; only this authenticator grants it. */
    public function testIdentityCarriesRoleService(): void
    {
        $auth = $this->createAuthenticator();
        $token = $this->mintToken('user-42', 'alice@example.com', [], 'nexus-sharing');

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);

        self::assertContains(DelegationJwtAuthenticator::ROLE_SERVICE, $auth->authenticate($request)->getUser()->getRoles());
    }

    public function testAuthenticateRejectsInvalidSignature(): void
    {
        $auth = $this->createAuthenticator();

        // Mint with a different secret
        $badConfig = Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText('wrong-secret-key-that-is-long-enough-for-hmac'),
        );
        $now = $this->clock->now();
        $token = $badConfig->builder()
            ->issuedAt($now)
            ->expiresAt($now->modify('+60 seconds'))
            ->relatedTo('user-1')
            ->withClaim('caller', 'nexus-auth')
            ->getToken($badConfig->signer(), $badConfig->signingKey())
            ->toString();

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);

        $this->expectException(AuthenticationException::class);
        $auth->authenticate($request);
    }

    public function testAuthenticateRejectsExpiredToken(): void
    {
        $auth = $this->createAuthenticator();

        // Mint token that expired 5 minutes ago (well beyond 30s leeway)
        $now = $this->clock->now();
        $token = $this->jwtConfig->builder()
            ->issuedAt($now->modify('-10 minutes'))
            ->expiresAt($now->modify('-5 minutes'))
            ->relatedTo('user-1')
            ->withClaim('caller', 'nexus-auth')
            ->getToken($this->jwtConfig->signer(), $this->jwtConfig->signingKey())
            ->toString();

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);

        $this->expectException(AuthenticationException::class);
        $auth->authenticate($request);
    }

    public function testAuthenticateRejectsDisallowedCaller(): void
    {
        $auth = $this->createAuthenticator('nexus-auth,nexus-frontend');
        $token = $this->mintToken('user-1', 'bob@example.com', ['ROLE_USER'], 'evil-service');

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('not allowed');
        $auth->authenticate($request);
    }

    public function testAuthenticateAllowsListedCaller(): void
    {
        $auth = $this->createAuthenticator('nexus-auth,nexus-frontend');
        $token = $this->mintToken('user-1', 'bob@example.com', ['ROLE_USER'], 'nexus-auth');

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);

        $passport = $auth->authenticate($request);
        self::assertSame('user-1', $passport->getUser()->getUserIdentifier());
    }

    public function testAuthenticateAcceptsAnyCallerWhenListEmpty(): void
    {
        $auth = $this->createAuthenticator('');
        $token = $this->mintToken('user-1', 'bob@example.com', ['ROLE_USER'], 'any-service');

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);

        $passport = $auth->authenticate($request);
        self::assertSame('user-1', $passport->getUser()->getUserIdentifier());
    }

    public function testAuthenticateRejectsGarbage(): void
    {
        $auth = $this->createAuthenticator();
        $request = new Request();
        $request->headers->set('Authorization', 'Bearer not-a-jwt');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid delegation token');
        $auth->authenticate($request);
    }

    public function testOnAuthenticationFailureReturns401(): void
    {
        $auth = $this->createAuthenticator();
        $request = new Request();
        $exception = new AuthenticationException('test');

        $response = $auth->onAuthenticationFailure($request, $exception);
        self::assertSame(401, $response->getStatusCode());
    }
}
