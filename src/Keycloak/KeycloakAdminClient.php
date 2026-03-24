<?php

namespace App\Keycloak;

use App\Contract\IdpCreateUserRequest;
use App\Contract\IdpUpdateUserRequest;
use App\Contract\IdentityProviderInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class KeycloakAdminClient implements IdentityProviderInterface
{
    private ?string $cachedToken = null;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $baseUrl,
        private string $realm,
        private string $clientId,
        private string $clientSecret,
    ) {}

    public function createUser(IdpCreateUserRequest $request): string
    {
        $response = $this->httpClient->request('POST', $this->adminUrl('/users'), [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken(),
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'username' => $request->username,
                'email' => $request->email,
                'firstName' => $request->firstName,
                'lastName' => $request->lastName,
                'enabled' => true,
                'emailVerified' => false,
            ],
        ]);

        if ($response->getStatusCode() !== 201) {
            throw new \RuntimeException(sprintf(
                'Keycloak user creation failed with status %d: %s',
                $response->getStatusCode(),
                $response->getContent(false),
            ));
        }

        $location = $response->getHeaders()['location'][0] ?? '';
        $keycloakId = basename(parse_url($location, PHP_URL_PATH));

        if ($keycloakId === '' || $keycloakId === false) {
            throw new \RuntimeException('Keycloak did not return a user Location header');
        }

        $this->setTemporaryPassword($keycloakId, $request->temporaryPassword);

        return $keycloakId;
    }

    public function updateUser(string $idpId, IdpUpdateUserRequest $request): void
    {
        $payload = array_filter([
            'email' => $request->email,
            'firstName' => $request->firstName,
            'lastName' => $request->lastName,
        ], fn ($v) => $v !== null);

        if (empty($payload)) {
            return;
        }

        $response = $this->httpClient->request('PUT', $this->adminUrl('/users/' . $idpId), [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken(),
                'Content-Type' => 'application/json',
            ],
            'json' => $payload,
        ]);

        if ($response->getStatusCode() !== 204) {
            throw new \RuntimeException(sprintf(
                'Keycloak user update failed with status %d: %s',
                $response->getStatusCode(),
                $response->getContent(false),
            ));
        }
    }

    public function deleteUser(string $idpId): void
    {
        $response = $this->httpClient->request('DELETE', $this->adminUrl('/users/' . $idpId), [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken(),
            ],
        ]);

        if ($response->getStatusCode() !== 204) {
            throw new \RuntimeException(sprintf(
                'Keycloak user deletion failed with status %d: %s',
                $response->getStatusCode(),
                $response->getContent(false),
            ));
        }
    }

    private function setTemporaryPassword(string $keycloakId, string $password): void
    {
        $response = $this->httpClient->request(
            'PUT',
            $this->adminUrl('/users/' . $keycloakId . '/reset-password'),
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->getAccessToken(),
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'type' => 'password',
                    'value' => $password,
                    'temporary' => true,
                ],
            ],
        );

        if ($response->getStatusCode() !== 204) {
            throw new \RuntimeException(sprintf(
                'Keycloak set password failed with status %d: %s',
                $response->getStatusCode(),
                $response->getContent(false),
            ));
        }
    }

    private function getAccessToken(): string
    {
        if ($this->cachedToken !== null) {
            return $this->cachedToken;
        }

        $response = $this->httpClient->request('POST', sprintf('%s/realms/%s/protocol/openid-connect/token', $this->baseUrl, $this->realm), [
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => [
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
            ],
        ]);

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException(sprintf(
                'Keycloak token request failed with status %d',
                $response->getStatusCode(),
            ));
        }

        $data = $response->toArray();
        $this->cachedToken = $data['access_token'];

        return $this->cachedToken;
    }

    private function adminUrl(string $path): string
    {
        return sprintf('%s/admin/realms/%s%s', $this->baseUrl, $this->realm, $path);
    }
}
