<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches Keycloak's JWKS from the in-network certs endpoint (OIDC_JWKS_URL) and
 * caches it for five minutes; AccessTokenVerifier asks for a fresh copy when a
 * token names a key id it doesn't know yet (key rotation).
 */
final class HttpJwksProvider implements JwksProvider
{
    private const CACHE_KEY = 'oidc.jwks';
    private const TTL_SECONDS = 300;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly string $jwksUrl,
    ) {}

    public function keys(bool $refresh = false): array
    {
        if ($refresh) {
            $this->cache->delete(self::CACHE_KEY);
        }

        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::TTL_SECONDS);
            $jwks = $this->httpClient->request('GET', $this->jwksUrl, ['timeout' => 5])->toArray();
            if (!isset($jwks['keys']) || !is_array($jwks['keys'])) {
                throw new \RuntimeException('JWKS response has no keys');
            }

            return $jwks;
        });
    }
}
