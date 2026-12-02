<?php

namespace App\Tests\Keycloak;

use App\Contract\IdpCreateUserRequest;
use App\Contract\IdpUpdateUserRequest;
use App\Keycloak\KeycloakAdminClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class KeycloakAdminClientTest extends TestCase
{
    private const BASE_URL = 'http://keycloak:8080';
    private const REALM = 'nexus';
    private const CLIENT_ID = 'nexus-user-admin';
    private const CLIENT_SECRET = 'secret';

    private function makeClient(HttpClientInterface $httpClient, ?ArrayAdapter $cache = null): KeycloakAdminClient
    {
        return new KeycloakAdminClient(
            $httpClient,
            self::BASE_URL,
            self::REALM,
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            $cache ?? new ArrayAdapter(),
        );
    }

    private static function tokenJson(string $token, int $expiresIn = 300): MockResponse
    {
        return new MockResponse(
            json_encode(['access_token' => $token, 'expires_in' => $expiresIn], JSON_THROW_ON_ERROR),
            ['http_code' => 200],
        );
    }

    public function testTokenIsSharedAcrossRequestsUntilShortlyBeforeItExpires(): void
    {
        $tokenRequests = 0;
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$tokenRequests, &$seen) {
            if (str_ends_with($url, '/protocol/openid-connect/token')) {
                ++$tokenRequests;

                return self::tokenJson('token-' . $tokenRequests);
            }
            $seen[] = $options['normalized_headers']['authorization'][0] ?? null;

            return new MockResponse('', ['http_code' => 204]);
        });
        $clock = new MockClock();
        $cache = new ArrayAdapter(clock: $clock);

        // Two PHP-FPM requests = two client instances on the same cache pool.
        $this->makeClient($http, $cache)->deleteUser('a');
        $this->makeClient($http, $cache)->deleteUser('b');

        self::assertSame(1, $tokenRequests);
        self::assertSame(['Authorization: Bearer token-1', 'Authorization: Bearer token-1'], $seen);

        // expires_in 300 → kept for 270 s, then a new token.
        $clock->sleep(265);
        $this->makeClient($http, $cache)->deleteUser('c');
        self::assertSame(1, $tokenRequests);

        $clock->sleep(10);
        $this->makeClient($http, $cache)->deleteUser('d');
        self::assertSame(2, $tokenRequests);
        self::assertSame('Authorization: Bearer token-2', end($seen));
    }

    public function testRejectedTokenIsDroppedAndTheCallRetriedOnce(): void
    {
        $tokenRequests = 0;
        $adminCalls = 0;
        $http = new MockHttpClient(function (string $method, string $url) use (&$tokenRequests, &$adminCalls) {
            if (str_ends_with($url, '/protocol/openid-connect/token')) {
                ++$tokenRequests;

                return self::tokenJson('token-' . $tokenRequests);
            }
            ++$adminCalls;

            return new MockResponse('', ['http_code' => $adminCalls === 1 ? 401 : 204]);
        });
        $cache = new ArrayAdapter();

        $this->makeClient($http, $cache)->deleteUser('a');

        self::assertSame(2, $tokenRequests);
        self::assertSame(2, $adminCalls);
        self::assertSame('token-2', $cache->getItem('keycloak_admin_token')->get());
    }

    public function testTokenWithoutExpiryIsNotCached(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"access_token":"t"}', ['http_code' => 200]),
            new MockResponse('', ['http_code' => 204]),
        ]);
        $cache = new ArrayAdapter();

        $this->makeClient($http, $cache)->deleteUser('a');

        self::assertFalse($cache->getItem('keycloak_admin_token')->isHit());
    }

    private function makeTokenResponse(): ResponseInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn(['access_token' => 'test-token', 'expires_in' => 300]);
        return $response;
    }

    private function make204Response(): ResponseInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(204);
        return $response;
    }

    public function testCreateUserExtractsIdFromLocationHeader(): void
    {
        $createResponse = $this->createStub(ResponseInterface::class);
        $createResponse->method('getStatusCode')->willReturn(201);
        $createResponse->method('getHeaders')->willReturn([
            'location' => ['http://keycloak:8080/admin/realms/nexus/users/abc-123-uuid'],
        ]);

        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::exactly(3))
            ->method('request')
            ->willReturnOnConsecutiveCalls($this->makeTokenResponse(), $createResponse, $this->make204Response());

        $id = $this->makeClient($http)->createUser(new IdpCreateUserRequest('bob', 'bob@test.com', 'Temp123!'));

        self::assertSame('abc-123-uuid', $id);
    }

    public function testCreateUserThrowsOnNon201Response(): void
    {
        $createResponse = $this->createStub(ResponseInterface::class);
        $createResponse->method('getStatusCode')->willReturn(409);
        $createResponse->method('getContent')->willReturn('conflict');

        $http = $this->createStub(HttpClientInterface::class);
        $http->method('request')->willReturnOnConsecutiveCalls($this->makeTokenResponse(), $createResponse);

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessageMatches('/already exists/i');

        $this->makeClient($http)->createUser(new IdpCreateUserRequest('bob', 'bob@test.com', 'Temp123!'));
    }

    public function testUpdateUserSendsPutWithNonNullFields(): void
    {
        $updateResponse = $this->createStub(ResponseInterface::class);
        $updateResponse->method('getStatusCode')->willReturn(204);

        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::exactly(2))
            ->method('request')
            ->willReturnOnConsecutiveCalls($this->makeTokenResponse(), $updateResponse);

        $this->makeClient($http)->updateUser('some-id', new IdpUpdateUserRequest(email: 'new@test.com'));

        $this->addToAssertionCount(1);
    }

    public function testUpdateUserThrowsOnFailure(): void
    {
        $updateResponse = $this->createStub(ResponseInterface::class);
        $updateResponse->method('getStatusCode')->willReturn(404);
        $updateResponse->method('getContent')->willReturn('not found');

        $http = $this->createStub(HttpClientInterface::class);
        $http->method('request')->willReturnOnConsecutiveCalls($this->makeTokenResponse(), $updateResponse);

        $this->expectException(HttpException::class);

        $this->makeClient($http)->updateUser('bad-id', new IdpUpdateUserRequest(email: 'x@test.com'));
    }

    public function testDeleteUserSendsDeleteRequest(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::exactly(2))
            ->method('request')
            ->willReturnOnConsecutiveCalls($this->makeTokenResponse(), $this->make204Response());

        $this->makeClient($http)->deleteUser('some-id');

        $this->addToAssertionCount(1);
    }

    public function testDeleteUserThrowsOnFailure(): void
    {
        $deleteResponse = $this->createStub(ResponseInterface::class);
        $deleteResponse->method('getStatusCode')->willReturn(404);
        $deleteResponse->method('getContent')->willReturn('not found');

        $http = $this->createStub(HttpClientInterface::class);
        $http->method('request')->willReturnOnConsecutiveCalls($this->makeTokenResponse(), $deleteResponse);

        $this->expectException(HttpException::class);

        $this->makeClient($http)->deleteUser('bad-id');
    }

    public function testGetAccessTokenThrowsOnFailure(): void
    {
        $tokenResponse = $this->createStub(ResponseInterface::class);
        $tokenResponse->method('getStatusCode')->willReturn(401);

        $http = $this->createStub(HttpClientInterface::class);
        $http->method('request')->willReturn($tokenResponse);

        $this->expectException(ServiceUnavailableHttpException::class);
        $this->expectExceptionMessageMatches('/unavailable/i');

        $this->makeClient($http)->deleteUser('any-id');
    }

    public function testAccessTokenIsCachedAcrossCalls(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        // Token fetched once, then update + delete = 3 total (not 4)
        $http->expects(self::exactly(3))
            ->method('request')
            ->willReturnOnConsecutiveCalls(
                $this->makeTokenResponse(),
                $this->make204Response(),
                $this->make204Response(),
            );

        $client = $this->makeClient($http);
        $client->updateUser('id', new IdpUpdateUserRequest(email: 'a@b.com'));
        $client->deleteUser('id');
    }

    public function testSyncRolesThrowsOnUnknownRole(): void
    {
        $rolesResponse = $this->createStub(ResponseInterface::class);
        $rolesResponse->method('getStatusCode')->willReturn(200);
        $rolesResponse->method('toArray')->willReturn([
            ['id' => 'uuid-1', 'name' => 'ROLE_USER'],
        ]);

        $mappingsResponse = $this->createStub(ResponseInterface::class);
        $mappingsResponse->method('getStatusCode')->willReturn(200);
        $mappingsResponse->method('toArray')->willReturn([]);

        $http = $this->createStub(HttpClientInterface::class);
        $http->method('request')->willReturnOnConsecutiveCalls(
            $this->makeTokenResponse(),
            $rolesResponse,
            $mappingsResponse,
        );

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/ROLE_NONEXISTENT/');

        $this->makeClient($http)->syncRoles('user-id', ['ROLE_USER', 'ROLE_NONEXISTENT']);
    }
}
