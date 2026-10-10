<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\JwksProvider;
use Firebase\JWT\JWT;

/**
 * A local issuer for tests: its own RSA key pair served as a JWKS, so the
 * authenticator verifies real signatures (TKT-126).
 */
final class TestOidc implements JwksProvider
{
    public const ISSUER = 'http://auth.test/realms/nexus';
    public const AUDIENCE = 'nexus-api';

    private string $privateKey;
    /** @var array<string, string> */
    private array $publicJwk;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        $this->privateKey = $privateKey;
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $b64 = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $this->publicJwk = [
            'kid' => 'test', 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig',
            'n' => $b64($rsa['n']), 'e' => $b64($rsa['e']),
        ];
    }

    public function keys(bool $refresh = false): array
    {
        return ['keys' => [$this->publicJwk]];
    }

    /**
     * @param list<string>        $roles  realm roles
     * @param array<string, mixed> $claims overrides (iss, aud, exp, typ, ...)
     */
    public function token(string $sub, array $roles = ['ROLE_USER'], array $claims = []): string
    {
        $now = time();

        return JWT::encode([
            'typ' => 'Bearer',
            'sub' => $sub,
            'iss' => self::ISSUER,
            'aud' => [self::AUDIENCE, 'account'],
            'iat' => $now,
            'exp' => $now + 300,
            'email' => $sub . '@example.test',
            'preferred_username' => $sub,
            'realm_access' => ['roles' => $roles],
            ...$claims,
        ], $this->privateKey, 'RS256', 'test');
    }
}
