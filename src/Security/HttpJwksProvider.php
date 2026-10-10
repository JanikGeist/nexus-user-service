<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches Keycloak's JWKS from the in-network certs endpoint (OIDC_JWKS_URL) and
 * caches it for five minutes; AccessTokenVerifier asks for a fresh copy when a
 * token names a key id it doesn't know yet (key rotation). Such a forced fetch
 * happens at most once per 30 s, so a flood of tokens with made-up key ids
 * can't hammer Keycloak (the Node services' jose has the same cooldown).
 */
final class HttpJwksProvider implements JwksProvider
{
    private const CACHE_KEY = 'oidc.jwks';
    private const TTL_SECONDS = 300;
    private const REFRESH_LOCK_KEY = 'oidc.jwks.refresh_lock';
    private const REFRESH_COOLDOWN_SECONDS = 30;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly string $jwksUrl,
    ) {}

    public function keys(bool $refresh = false): array
    {
        if ($refresh && $this->claimRefresh()) {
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

    /** True for the first forced refresh in a cooldown window, false for the rest. */
    private function claimRefresh(): bool
    {
        $claimed = false;
        $this->cache->get(self::REFRESH_LOCK_KEY, function (ItemInterface $item) use (&$claimed): bool {
            $item->expiresAfter(self::REFRESH_COOLDOWN_SECONDS);
            $claimed = true;

            return true;
        });

        return $claimed;
    }
}
