<?php

namespace App\Tests\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccessTokenVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Boots the real kernel with config/packages/security.yaml, so the access rules
 * themselves are under test, not just the authenticators: /internal answers only
 * other services' Keycloak tokens, never a forwarded (browser) identity, not even an admin's.
 * The repository is stubbed, so no database is needed (CI runs with an empty .env).
 */
final class InternalAccessTest extends WebTestCase
{
    private const ENV = [
        'APP_SECRET' => 'test',
        'DEFAULT_URI' => 'http://localhost',
        'DATABASE_URL' => 'mysql://test:test@127.0.0.1:3306/test?serverVersion=8.0',
        'JWT_LEEWAY_SECONDS' => '30',
        'ALLOWED_CALLERS' => 'nexus-sharing',
        'AVATAR_STORAGE_PATH' => '/tmp',
        'KEYCLOAK_BASE_URL' => 'http://keycloak.invalid',
        'KEYCLOAK_REALM' => 'nexus',
        'KEYCLOAK_ADMIN_CLIENT_ID' => 'test',
        'KEYCLOAK_ADMIN_CLIENT_SECRET' => 'test',
        'OIDC_ISSUER' => TestOidc::ISSUER,
        'OIDC_JWKS_URL' => 'http://keycloak.invalid/certs',
    ];

    /** @var array<string, array{mixed, mixed}> */
    private array $previousEnv = [];

    private KernelBrowser $client;

    private static ?TestOidc $oidc = null;

    protected function setUp(): void
    {
        foreach (self::ENV as $name => $value) {
            $this->previousEnv[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        $this->client = static::createClient();

        $user = (new User())
            ->setIdpId('cd816a5e-d519-4009-b111-ae5893144cf4')
            ->setEmail('admin@example.com')
            ->setUsername('admin')
            ->setRoles([]);
        $repository = $this->createStub(UserRepository::class);
        $repository->method('findByUsername')->willReturn($user);
        $repository->method('findByIdpId')->willReturn($user);
        static::getContainer()->set(UserRepository::class, $repository);
        // Tokens from the local test issuer instead of Keycloak's JWKS (TKT-126).
        self::$oidc ??= new TestOidc();
        static::getContainer()->set(
            AccessTokenVerifier::class,
            new AccessTokenVerifier(self::$oidc, TestOidc::ISSUER, TestOidc::AUDIENCE),
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->previousEnv as $name => [$env, $server]) {
            if ($env === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $env;
            }
            if ($server === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function internalPaths(): iterable
    {
        yield 'lookup' => ['/internal/users/lookup?username=admin'];
        yield 'by id' => ['/internal/users/cd816a5e-d519-4009-b111-ae5893144cf4'];
        yield 'by role' => ['/internal/users/by-role?role=ROLE_ADMIN'];
    }

    #[DataProvider('internalPaths')]
    public function testForwardedIdentityIsRefused(string $path): void
    {
        $this->client->request('GET', $path, server: [
            // A real admin session, even one whose token lists ROLE_SERVICE, never reaches /internal.
            'HTTP_X_AUTH_REQUEST_ACCESS_TOKEN' => self::$oidc->token(
                'cd816a5e-d519-4009-b111-ae5893144cf4',
                ['ROLE_ADMIN', 'ROLE_USER', 'ROLE_SERVICE'],
            ),
            'HTTP_X_AUTH_REQUEST_USER' => 'cd816a5e-d519-4009-b111-ae5893144cf4',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString('admin@example.com', (string) $this->client->getResponse()->getContent());
    }

    #[DataProvider('internalPaths')]
    public function testUnauthenticatedIsRefused(string $path): void
    {
        $this->client->request('GET', $path);

        // JsonExceptionListener renders the denial before the entry point would answer 401.
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
    }

    public function testServiceTokenIsAllowed(): void
    {
        $this->client->request('GET', '/internal/users/lookup?username=admin', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::$oidc->serviceToken('nexus-sharing'),
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('cd816a5e-d519-4009-b111-ae5893144cf4', json_decode((string) $this->client->getResponse()->getContent(), true)['id']);
    }

    /** @return iterable<string, array{callable(TestOidc): string}> */
    public static function refusedServiceTokens(): iterable
    {
        yield 'caller not allowed' => [fn (TestOidc $o) => $o->serviceToken('nexus-todos')];
        yield 'addressed to another service' => [fn (TestOidc $o) => $o->serviceToken('nexus-sharing', 'nexus-files')];
        yield 'several audiences' => [fn (TestOidc $o) => $o->serviceToken('nexus-sharing', claims: ['aud' => ['nexus-user', 'nexus-files']])];
        yield 'a browser token' => [fn (TestOidc $o) => $o->token('cd816a5e-d519-4009-b111-ae5893144cf4', ['ROLE_ADMIN', 'ROLE_SERVICE'])];
        yield 'expired' => [fn (TestOidc $o) => $o->serviceToken('nexus-sharing', claims: ['exp' => time() - 120])];
    }

    /** @param callable(TestOidc): string $token */
    #[DataProvider('refusedServiceTokens')]
    public function testServiceTokenIsRefused(callable $token): void
    {
        $this->client->request('GET', '/internal/users/lookup?username=admin', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token(self::$oidc),
        ]);

        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
        self::assertStringNotContainsString('admin@example.com', (string) $this->client->getResponse()->getContent());
    }
}
