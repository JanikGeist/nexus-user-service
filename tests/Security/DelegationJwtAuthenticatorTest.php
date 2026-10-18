<?php

namespace App\Tests\Security;

use App\Security\DelegationJwtAuthenticator;
use App\Security\ForwardedIdentity;
use Lcobucci\JWT\Builder;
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
    private const ISSUER = 'http://auth.localhost';

    private Configuration $jwtConfig;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        $this->jwtConfig = Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText(self::SECRET),
        );

        $this->clock = self::clockAt(new \DateTimeImmutable('2026-01-01 12:00:00', new \DateTimeZone('UTC')));
    }

    private static function clockAt(\DateTimeImmutable $now): ClockInterface
    {
        return new class ($now) implements ClockInterface {
            public function __construct(private \DateTimeImmutable $now)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };
    }

    private function createAuthenticator(string $allowedCallers = 'nexus-sharing'): DelegationJwtAuthenticator
    {
        return new DelegationJwtAuthenticator(
            signingKey: self::SECRET,
            issuer: self::ISSUER,
            leewaySeconds: 30,
            clock: $this->clock,
            allowedCallers: $allowedCallers,
        );
    }

    /** A builder for a valid token; tests take claims away or change them. */
    private function builder(string $caller = 'nexus-sharing', int $ttl = 60): Builder
    {
        $now = $this->clock->now();

        return $this->jwtConfig->builder()
            ->issuedBy(self::ISSUER)
            ->permittedFor('nexus-user')
            ->issuedAt($now)
            ->expiresAt($now->modify("+{$ttl} seconds"))
            ->withClaim('caller', $caller);
    }

    private function sign(Builder $builder): string
    {
        return $builder->getToken($this->jwtConfig->signer(), $this->jwtConfig->signingKey())->toString();
    }

    private function bearer(string $token): Request
    {
        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);

        return $request;
    }

    private function assertRejected(string $token): void
    {
        $this->expectException(AuthenticationException::class);
        $this->createAuthenticator()->authenticate($this->bearer($token));
    }

    public function testSupportsBearerTokenWithoutUserIdHeader(): void
    {
        self::assertTrue($this->createAuthenticator()->supports($this->bearer('some-token')));
    }

    public function testDoesNotSupportBearerWithUserIdHeader(): void
    {
        $request = $this->bearer('some-token');
        $request->headers->set('X-Auth-Request-User', 'idp-1');

        self::assertFalse($this->createAuthenticator()->supports($request));
    }

    public function testDoesNotSupportMissingAuthorization(): void
    {
        self::assertFalse($this->createAuthenticator()->supports(new Request()));
    }

    public function testAuthenticatesAValidTokenAsTheUserInSub(): void
    {
        $token = $this->sign($this->builder()->relatedTo('user-42'));

        $user = $this->createAuthenticator()->authenticate($this->bearer($token))->getUser();

        self::assertInstanceOf(ForwardedIdentity::class, $user);
        self::assertSame('user-42', $user->getUserIdentifier());
    }

    public function testATokenWithoutSubIdentifiesTheCallingService(): void
    {
        $token = $this->sign($this->builder());

        $user = $this->createAuthenticator()->authenticate($this->bearer($token))->getUser();

        self::assertSame('service:nexus-sharing', $user->getUserIdentifier());
    }

    /** security.yaml requires ROLE_SERVICE on /internal; only this authenticator grants it. */
    public function testGrantsRoleService(): void
    {
        $token = $this->sign($this->builder()->relatedTo('user-42'));

        $user = $this->createAuthenticator()->authenticate($this->bearer($token))->getUser();

        self::assertContains(DelegationJwtAuthenticator::ROLE_SERVICE, $user->getRoles());
    }

    public function testIgnoresRolesAndEmailClaims(): void
    {
        $token = $this->sign($this->builder()
            ->relatedTo('user-42')
            ->withClaim('roles', ['ROLE_ADMIN', 'ROLE_USER'])
            ->withClaim('email', 'alice@example.com'));

        $user = $this->createAuthenticator()->authenticate($this->bearer($token))->getUser();

        self::assertNotContains('ROLE_ADMIN', $user->getRoles());
        self::assertSame('', $user->getEmail());
    }

    public function testRejectsAnInvalidSignature(): void
    {
        $badConfig = Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText('wrong-secret-key-that-is-long-enough-for-hmac'),
        );
        $now = $this->clock->now();
        $token = $badConfig->builder()
            ->issuedBy(self::ISSUER)
            ->permittedFor('nexus-user')
            ->issuedAt($now)
            ->expiresAt($now->modify('+60 seconds'))
            ->withClaim('caller', 'nexus-sharing')
            ->getToken($badConfig->signer(), $badConfig->signingKey())
            ->toString();

        $this->assertRejected($token);
    }

    public function testRejectsAnExpiredToken(): void
    {
        $now = $this->clock->now();
        $this->assertRejected($this->sign($this->builder()
            ->issuedAt($now->modify('-6 minutes'))
            ->expiresAt($now->modify('-5 minutes'))));
    }

    public function testRejectsATokenWithoutExp(): void
    {
        $this->assertRejected($this->sign($this->jwtConfig->builder()
            ->issuedBy(self::ISSUER)
            ->permittedFor('nexus-user')
            ->issuedAt($this->clock->now())
            ->withClaim('caller', 'nexus-sharing')));
    }

    public function testRejectsATokenWithoutIat(): void
    {
        $this->assertRejected($this->sign($this->jwtConfig->builder()
            ->issuedBy(self::ISSUER)
            ->permittedFor('nexus-user')
            ->expiresAt($this->clock->now()->modify('+60 seconds'))
            ->withClaim('caller', 'nexus-sharing')));
    }

    public function testRejectsATokenThatLivesLongerThan60Seconds(): void
    {
        $this->assertRejected($this->sign($this->builder(ttl: 61)));
    }

    public function testRejectsATokenFromAnotherIssuer(): void
    {
        $this->assertRejected($this->sign($this->builder()->issuedBy('http://evil')));
    }

    public function testRejectsATokenAddressedToAnotherService(): void
    {
        $now = $this->clock->now();
        $this->assertRejected($this->sign($this->jwtConfig->builder()
            ->issuedBy(self::ISSUER)
            ->permittedFor('nexus-sharing')
            ->issuedAt($now)
            ->expiresAt($now->modify('+60 seconds'))
            ->withClaim('caller', 'nexus-sharing')));
    }

    public function testRejectsATokenWithoutAudience(): void
    {
        $now = $this->clock->now();
        $this->assertRejected($this->sign($this->jwtConfig->builder()
            ->issuedBy(self::ISSUER)
            ->issuedAt($now)
            ->expiresAt($now->modify('+60 seconds'))
            ->withClaim('caller', 'nexus-sharing')));
    }

    public function testRejectsADisallowedCaller(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('not allowed');
        $this->createAuthenticator('nexus-sharing,nexus-notifications')
            ->authenticate($this->bearer($this->sign($this->builder('evil-service'))));
    }

    public function testAcceptsAListedCaller(): void
    {
        $token = $this->sign($this->builder('nexus-notifications')->relatedTo('user-1'));

        $passport = $this->createAuthenticator('nexus-sharing, nexus-notifications')->authenticate($this->bearer($token));

        self::assertSame('user-1', $passport->getUser()->getUserIdentifier());
    }

    public function testRefusesToStartWithAnEmptyAllowList(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ALLOWED_CALLERS');
        $this->createAuthenticator(' , ');
    }

    public function testRefusesToStartWithoutAnIssuer(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DelegationJwtAuthenticator(signingKey: self::SECRET, issuer: '', allowedCallers: 'nexus-sharing');
    }

    public function testRejectsGarbage(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid delegation token');
        $this->createAuthenticator()->authenticate($this->bearer('not-a-jwt'));
    }

    /**
     * The token nexus-authz pins in test/contract.spec.ts (nexus-packages): what the
     * NestJS services sign must keep verifying here. Its audience is that test's
     * service name, `nexus-test`.
     */
    public function testAcceptsTheTokenPinnedByNexusAuthz(): void
    {
        $fixture = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJjYWxsZXIiOiJuZXh1cy1wbGFudHMiLCJzdWIiOiI5YjJmNmEzZS0xYzRkLTRlNWYtOGE3Yi0wYzFkMmUzZjRhNWIiLCJpYXQiOjE3OTAwMDAwMDAsImV4cCI6MTc5MDAwMDA2MCwiaXNzIjoiaHR0cDovL2F1dGgudGVzdCIsImF1ZCI6Im5leHVzLXRlc3QifQ.8ual8DFX1SXk9y7kbtVdNwKmVkD_TZSh9eBiWZ8kIW8';
        $auth = new DelegationJwtAuthenticator(
            signingKey: 'test-secret-at-least-32-bytes-long!!',
            issuer: 'http://auth.test',
            clock: self::clockAt(new \DateTimeImmutable('@1790000010')),
            allowedCallers: 'nexus-plants',
            audience: 'nexus-test',
        );

        $user = $auth->authenticate($this->bearer($fixture))->getUser();

        self::assertSame('9b2f6a3e-1c4d-4e5f-8a7b-0c1d2e3f4a5b', $user->getUserIdentifier());
    }

    public function testOnAuthenticationFailureReturns401(): void
    {
        $response = $this->createAuthenticator()->onAuthenticationFailure(new Request(), new AuthenticationException('test'));

        self::assertSame(401, $response->getStatusCode());
    }
}
