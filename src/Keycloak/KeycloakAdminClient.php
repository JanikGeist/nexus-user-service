<?php

namespace App\Keycloak;

use App\Contract\IdpCreateUserRequest;
use App\Contract\IdpUpdateUserRequest;
use App\Contract\IdentityProviderInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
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

        if ($response->getStatusCode() === 409) {
            throw new ConflictHttpException('A user with that username or email already exists');
        }
        if ($response->getStatusCode() !== 201) {
            throw new HttpException(502, sprintf(
                'Identity provider rejected user creation (status %d)',
                $response->getStatusCode(),
            ));
        }

        $location = $response->getHeaders()['location'][0] ?? '';
        $keycloakId = basename(parse_url($location, PHP_URL_PATH));

        if ($keycloakId === '' || $keycloakId === false) {
            throw new HttpException(502, 'Identity provider did not return a user location');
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
            throw new HttpException(502, sprintf(
                'Identity provider rejected user update (status %d)',
                $response->getStatusCode(),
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
            throw new HttpException(502, sprintf(
                'Identity provider rejected user deletion (status %d)',
                $response->getStatusCode(),
            ));
        }
    }

    public function syncRoles(string $idpId, array $roleNames): void
    {
        $appRoles = array_filter($roleNames, fn (string $r) => str_starts_with($r, 'ROLE_'));

        // Fetch all realm roles keyed by name to get their IDs
        $allRoles = $this->fetchRealmRoles();

        // Fetch current user realm role mappings
        $currentMappings = $this->fetchUserRoleMappings($idpId);
        $currentAppMappings = array_filter(
            $currentMappings,
            fn (array $r) => str_starts_with($r['name'], 'ROLE_')
        );
        $currentAppNames = array_column(array_values($currentAppMappings), 'name');

        $unknownRoles = array_values(array_filter($appRoles, fn (string $name) => !isset($allRoles[$name])));
        if (!empty($unknownRoles)) {
            throw new HttpException(422, sprintf(
                'Role(s) do not exist in identity provider: "%s"',
                implode('", "', $unknownRoles),
            ));
        }

        $toAdd = array_values(array_filter(
            array_map(fn (string $name) => $allRoles[$name], $appRoles),
            fn (array $r) => !in_array($r['name'], $currentAppNames, true)
        ));

        $toRemove = array_values(array_filter(
            $currentAppMappings,
            fn (array $r) => !in_array($r['name'], $appRoles, true)
        ));

        $headers = [
            'Authorization' => 'Bearer ' . $this->getAccessToken(),
            'Content-Type' => 'application/json',
        ];

        if (!empty($toRemove)) {
            $response = $this->httpClient->request('DELETE', $this->adminUrl('/users/' . $idpId . '/role-mappings/realm'), [
                'headers' => $headers,
                'json' => $toRemove,
            ]);
            if (!in_array($response->getStatusCode(), [200, 204], true)) {
                throw new HttpException(502, sprintf(
                    'Identity provider rejected role removal (status %d)',
                    $response->getStatusCode(),
                ));
            }
        }

        if (!empty($toAdd)) {
            $response = $this->httpClient->request('POST', $this->adminUrl('/users/' . $idpId . '/role-mappings/realm'), [
                'headers' => $headers,
                'json' => $toAdd,
            ]);
            if (!in_array($response->getStatusCode(), [200, 204], true)) {
                throw new HttpException(502, sprintf(
                    'Identity provider rejected role assignment (status %d)',
                    $response->getStatusCode(),
                ));
            }
        }
    }

    public function listRoles(): array
    {
        $all = $this->fetchRealmRoles();
        return array_values(array_filter(
            $all,
            fn (array $r) => str_starts_with($r['name'], 'ROLE_'),
        ));
    }

    public function createRole(string $name, ?string $description): void
    {
        $body = ['name' => $name];
        if ($description !== null) {
            $body['description'] = $description;
        }

        $response = $this->httpClient->request('POST', $this->adminUrl('/roles'), [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken(),
                'Content-Type' => 'application/json',
            ],
            'json' => $body,
        ]);

        if ($response->getStatusCode() === 409) {
            throw new ConflictHttpException('A role with that name already exists');
        }
        if ($response->getStatusCode() !== 201) {
            throw new HttpException(502, sprintf(
                'Identity provider rejected role creation (status %d)',
                $response->getStatusCode(),
            ));
        }
    }

    public function deleteRole(string $name): void
    {
        $response = $this->httpClient->request('DELETE', $this->adminUrl('/roles/' . rawurlencode($name)), [
            'headers' => ['Authorization' => 'Bearer ' . $this->getAccessToken()],
        ]);

        if ($response->getStatusCode() !== 204) {
            throw new HttpException(502, sprintf(
                'Identity provider rejected role deletion (status %d)',
                $response->getStatusCode(),
            ));
        }
    }

    private function fetchRealmRoles(): array
    {
        $response = $this->httpClient->request('GET', $this->adminUrl('/roles'), [
            'headers' => ['Authorization' => 'Bearer ' . $this->getAccessToken()],
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new HttpException(502, sprintf(
                'Identity provider rejected realm roles request (status %d)',
                $response->getStatusCode(),
            ));
        }
        $roles = $response->toArray();
        return array_combine(array_column($roles, 'name'), $roles);
    }

    private function fetchUserRoleMappings(string $idpId): array
    {
        $response = $this->httpClient->request('GET', $this->adminUrl('/users/' . $idpId . '/role-mappings/realm'), [
            'headers' => ['Authorization' => 'Bearer ' . $this->getAccessToken()],
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new HttpException(502, sprintf(
                'Identity provider rejected role mappings request (status %d)',
                $response->getStatusCode(),
            ));
        }
        return $response->toArray();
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
            throw new HttpException(502, sprintf(
                'Identity provider rejected password assignment (status %d)',
                $response->getStatusCode(),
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
            throw new ServiceUnavailableHttpException(null, 'Identity provider is unavailable');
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
