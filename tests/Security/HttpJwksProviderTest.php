<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\HttpJwksProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpJwksProviderTest extends TestCase
{
    private int $fetches = 0;

    private function provider(string $body = '{"keys":[{"kid":"a","kty":"RSA"}]}'): HttpJwksProvider
    {
        $client = new MockHttpClient(function () use ($body): MockResponse {
            ++$this->fetches;

            return new MockResponse($body);
        });

        return new HttpJwksProvider($client, new ArrayAdapter(), 'http://keycloak.test/certs');
    }

    public function testKeysAreFetchedOnceAndCached(): void
    {
        $provider = $this->provider();

        self::assertSame('a', $provider->keys()['keys'][0]['kid']);
        $provider->keys();

        self::assertSame(1, $this->fetches);
    }

    public function testRefreshFetchesAgain(): void
    {
        $provider = $this->provider();
        $provider->keys();

        $provider->keys(true);

        self::assertSame(2, $this->fetches);
    }

    public function testForcedRefreshesWithinTheCooldownUseTheCache(): void
    {
        $provider = $this->provider();
        $provider->keys(true);

        $provider->keys(true);
        $provider->keys(true);

        self::assertSame(1, $this->fetches);
    }

    public function testResponseWithoutKeysIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->provider('{"nokeys":true}')->keys();
    }
}
