<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\AccessTokenVerifier;
use App\Security\JwksProvider;
use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class AccessTokenVerifierTest extends TestCase
{
    private static TestOidc $oidc;

    public static function setUpBeforeClass(): void
    {
        self::$oidc = new TestOidc();
    }

    private function verifier(JwksProvider $jwks): AccessTokenVerifier
    {
        return new AccessTokenVerifier($jwks, TestOidc::ISSUER, TestOidc::AUDIENCE);
    }

    public function testKeyRotationIsPickedUpWithOneRefetch(): void
    {
        // The cache still holds the old key; Keycloak already signs with the new one.
        $jwks = new RotatingJwks(new TestOidc('old'), self::$oidc);

        $claims = $this->verifier($jwks)->verify(self::$oidc->token('idp-42'));

        self::assertSame('idp-42', $claims['sub']);
        self::assertSame(1, $jwks->refreshes);
    }

    public function testUnknownKeyIdFailsAfterOneRefetch(): void
    {
        $jwks = new RotatingJwks(self::$oidc, self::$oidc);

        try {
            $this->verifier($jwks)->verify((new TestOidc('unknown'))->token('idp-42'));
            self::fail('A token signed with an unknown key was accepted');
        } catch (AuthenticationException) {
            self::assertSame(1, $jwks->refreshes);
        }
    }

    public function testTokenWithoutSubIsRefused(): void
    {
        $claims = self::$oidc->claims('idp-42');
        unset($claims['sub']);

        $this->expectException(AuthenticationException::class);

        $this->verifier(self::$oidc)->verify(self::$oidc->sign($claims));
    }

    public static function forgedAlgorithms(): iterable
    {
        $claims = (new TestOidc())->claims('idp-42', ['ROLE_ADMIN']);
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

        // Signed with a shared secret instead of the realm's private key.
        yield 'HS256' => [JWT::encode($claims, 'any-secret-at-least-32-bytes-long!!', 'HS256', 'test')];
        yield 'alg none' => [
            $b64('{"alg":"none","typ":"JWT","kid":"test"}') . '.' . $b64((string) json_encode($claims)) . '.',
        ];
    }

    #[DataProvider('forgedAlgorithms')]
    public function testOtherAlgorithmsAreRefused(string $token): void
    {
        $this->expectException(AuthenticationException::class);

        $this->verifier(self::$oidc)->verify($token);
    }
}

/** Serves `$cached` until a refresh is asked for, then `$fresh`; counts the refreshes. */
final class RotatingJwks implements JwksProvider
{
    public int $refreshes = 0;

    public function __construct(private readonly JwksProvider $cached, private readonly JwksProvider $fresh) {}

    public function keys(bool $refresh = false): array
    {
        if ($refresh) {
            ++$this->refreshes;

            return $this->fresh->keys();
        }

        return $this->cached->keys();
    }
}
