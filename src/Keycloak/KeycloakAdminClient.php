<?php

namespace App\Keycloak;

use App\Contract\IdpCreateUserRequest;
use App\Contract\IdpUpdateUserRequest;
use App\Contract\IdentityProviderInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class KeycloakAdminClient implements IdentityProviderInterface
{
    private const TOKEN_CACHE_KEY = 'keycloak_admin_token';
    private const TOKEN_EXPIRY_MARGIN_SECONDS = 30;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $baseUrl,
        private string $realm,
        private string $clientId,
        private string $clientSecret,
        private CacheInterface $tokenCache,
    ) {}

    public function createUser(IdpCreateUserRequest $request): string
    {
        $response = $this->adminRequest('POST', $this->adminUrl('/users'), [
            'headers' => ['Content-Type' => 'application/json'],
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

        $response = $this->adminRequest('PUT', $this->adminUrl('/users/' . $idpId), [
            'headers' => ['Content-Type' => 'application/json'],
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
        $response = $this->adminRequest('DELETE', $this->adminUrl('/users/' . $idpId));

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

        $headers = ['Content-Type' => 'application/json'];

        if (!empty($toRemove)) {
            $response = $this->adminRequest('DELETE', $this->adminUrl('/users/' . $idpId . '/role-mappings/realm'), [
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
            $response = $this->adminRequest('POST', $this->adminUrl('/users/' . $idpId . '/role-mappings/realm'), [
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

    private function fetchRealmRoles(): array
    {
        $response = $this->adminRequest('GET', $this->adminUrl('/roles'));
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
        $response = $this->adminRequest('GET', $this->adminUrl('/users/' . $idpId . '/role-mappings/realm'));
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
        $response = $this->adminRequest(
            'PUT',
            $this->adminUrl('/users/' . $keycloakId . '/reset-password'),
            [
                'headers' => ['Content-Type' => 'application/json'],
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

    /**
     * One admin API call with the cached service token. A 401 means Keycloak no
     * longer accepts that token (revoked, realm keys rotated): it is dropped and
     * the call is retried once with a fresh one.
     *
     * @param array<string, mixed> $options
     */
    private function adminRequest(string $method, string $url, array $options = []): ResponseInterface
    {
        $response = $this->httpClient->request($method, $url, $this->withToken($options, $this->getAccessToken()));
        if ($response->getStatusCode() !== 401) {
            return $response;
        }

        $this->tokenCache->delete(self::TOKEN_CACHE_KEY);

        return $this->httpClient->request($method, $url, $this->withToken($options, $this->getAccessToken()));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function withToken(array $options, string $token): array
    {
        $options['headers'] = ['Authorization' => 'Bearer ' . $token] + ($options['headers'] ?? []);

        return $options;
    }

    /**
     * The client-credentials token, shared by every request of this container
     * until shortly before it expires (instead of one token per request).
     */
    private function getAccessToken(): string
    {
        return $this->tokenCache->get(self::TOKEN_CACHE_KEY, function (ItemInterface $item): string {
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
            $token = $data['access_token'] ?? null;
            if (!is_string($token) || $token === '') {
                throw new ServiceUnavailableHttpException(null, 'Identity provider returned no access token');
            }

            $expiresIn = is_int($data['expires_in'] ?? null) ? $data['expires_in'] : 0;
            // Renew 30 s early, so a token never expires between this check and Keycloak's.
            $item->expiresAfter(max(0, $expiresIn - self::TOKEN_EXPIRY_MARGIN_SECONDS));

            return $token;
        });
    }

    private function adminUrl(string $path): string
    {
        return sprintf('%s/admin/realms/%s%s', $this->baseUrl, $this->realm, $path);
    }
}
