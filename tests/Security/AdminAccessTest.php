<?php

namespace App\Tests\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccessTokenVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Boots the real kernel, so the forwarded-identity firewall and the #[IsGranted('ROLE_ADMIN')]
 * attribute listener are under test, not just the controllers (whose tests call methods directly).
 * A Symfony update that stopped either from running would let a plain user into the admin API.
 * The repository is stubbed, so no database is needed (CI runs with an empty .env).
 */
final class AdminAccessTest extends WebTestCase
{
    private const ENV = [
        'APP_SECRET' => 'test',
        'DEFAULT_URI' => 'http://localhost',
        'DATABASE_URL' => 'mysql://test:test@127.0.0.1:3306/test?serverVersion=8.0',
        'INTERNAL_JWT_SECRET' => 'admin-access-test-secret-key-0123456789',
        'INTERNAL_JWT_ISSUER' => 'http://auth.localhost',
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

    private const USER_SUB = 'b49d0a46-f43a-4939-9772-97f8dca33ae2';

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
            ->setIdpId(self::USER_SUB)
            ->setEmail('user@example.com')
            ->setUsername('user')
            ->setRoles([]);
        $repository = $this->createStub(UserRepository::class);
        $repository->method('findByIdpId')->willReturn($user);
        $repository->method('findPage')->willReturn(['items' => [], 'total' => 0]);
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

    /** @return iterable<string, array{string, string}> */
    public static function adminRequests(): iterable
    {
        yield 'GET /users' => ['GET', '/users'];
        // CVE-2026-45075: a HEAD request must not slip past a GET-only access check.
        yield 'HEAD /users' => ['HEAD', '/users'];
        yield 'GET /roles' => ['GET', '/roles'];
        yield 'HEAD /roles' => ['HEAD', '/roles'];
    }

    #[DataProvider('adminRequests')]
    public function testPlainUserIsRefused(string $method, string $path): void
    {
        $this->client->request($method, $path, server: [
            'HTTP_X_AUTH_REQUEST_ACCESS_TOKEN' => self::$oidc->token(self::USER_SUB, ['ROLE_USER']),
            'HTTP_X_AUTH_REQUEST_USER' => self::USER_SUB,
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    #[DataProvider('adminRequests')]
    public function testUnauthenticatedIsRefused(string $method, string $path): void
    {
        $this->client->request($method, $path);

        // JsonExceptionListener renders the denial before the entry point would answer 401.
        self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
    }

    /** Without this, the refusals above would also pass if every request were denied. */
    public function testAdminIsAllowed(): void
    {
        $this->client->request('GET', '/users', server: [
            'HTTP_X_AUTH_REQUEST_ACCESS_TOKEN' => self::$oidc->token(self::USER_SUB, ['ROLE_ADMIN']),
            'HTTP_X_AUTH_REQUEST_USER' => self::USER_SUB,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(0, json_decode((string) $this->client->getResponse()->getContent(), true)['total']);
    }
}
