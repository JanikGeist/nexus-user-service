<?php

declare(strict_types=1);

namespace App\Security;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Verifies Keycloak access tokens: RS256 signature against the realm's keys,
 * exp/nbf with leeway, the issuer, the audience and the type (Bearer) the
 * platform expects. Same rules as @janikgeist/nexus-authz. The audience is
 * nexus-api for the token oauth2-proxy passes along as X-Auth-Request-Access-Token
 * (TKT-126), and this service's own name for another service's token (TKT-125).
 */
final class AccessTokenVerifier
{
    private const ALGORITHM = 'RS256';

    public function __construct(
        private readonly JwksProvider $jwks,
        private readonly string $issuer,
        private readonly string $audience,
        private readonly int $leewaySeconds = 30,
    ) {
        if (trim($this->issuer) === '' || trim($this->audience) === '') {
            throw new \InvalidArgumentException('OIDC_ISSUER and OIDC_AUDIENCE must be set');
        }
    }

    /**
     * @param string|null $audience the `aud` required instead of the default (nexus-api)
     *
     * @return array<string, mixed> the verified claims
     */
    public function verify(string $token, ?string $audience = null): array
    {
        $audience ??= $this->audience;
        try {
            $claims = $this->decode($token, false);
        } catch (\UnexpectedValueException $e) {
            // An unknown key id may mean Keycloak rotated its keys: one fresh fetch.
            if (!str_contains($e->getMessage(), '"kid"')) {
                throw new AuthenticationException('Invalid access token', 0, $e);
            }
            try {
                $claims = $this->decode($token, true);
            } catch (\Throwable $retry) {
                throw new AuthenticationException('Invalid access token', 0, $retry);
            }
        } catch (\Throwable $e) {
            throw new AuthenticationException('Invalid access token', 0, $e);
        }

        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw new AuthenticationException('Access token iss is invalid');
        }
        $aud = $claims['aud'] ?? [];
        if (!in_array($audience, is_array($aud) ? $aud : [$aud], true)) {
            throw new AuthenticationException('Access token aud is invalid');
        }
        if (($claims['typ'] ?? null) !== 'Bearer') {
            throw new AuthenticationException('Not an access token');
        }
        if (!isset($claims['exp']) || !is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new AuthenticationException('Invalid access token');
        }

        return $claims;
    }

    /** @return array<string, mixed> */
    private function decode(string $token, bool $refresh): array
    {
        JWT::$leeway = $this->leewaySeconds;
        // Only signing keys: the realm also publishes an encryption key (RSA-OAEP).
        $jwks = $this->jwks->keys($refresh);
        $jwks['keys'] = array_values(array_filter(
            $jwks['keys'],
            fn (array $k) => ($k['use'] ?? 'sig') === 'sig' && ($k['kty'] ?? '') === 'RSA',
        ));
        $keys = JWK::parseKeySet($jwks, self::ALGORITHM);

        return json_decode((string) json_encode(JWT::decode($token, $keys)), true);
    }
}
