<?php

namespace App\Tests\Keycloak;

use App\Contract\IdpCreateUserRequest;
use App\Contract\IdpUpdateUserRequest;
use App\Keycloak\KeycloakAdminClient;
use PHPUnit\Framework\TestCase;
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

    private function makeClient(HttpClientInterface $httpClient): KeycloakAdminClient
    {
        return new KeycloakAdminClient($httpClient, self::BASE_URL, self::REALM, self::CLIENT_ID, self::CLIENT_SECRET);
    }

    private function makeTokenResponse(): ResponseInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('toArray')->willReturn(['access_token' => 'test-token']);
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
