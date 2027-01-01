<?php

namespace App\Tests\Controller\User;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccessTokenVerifier;
use App\Tests\Security\TestOidc;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Requests an avatar through the real kernel: the image's Content-Type depends on
 * the order of the response listeners, which the controller test doesn't see.
 * The repository is stubbed, so no database is needed (CI runs with an empty .env).
 */
final class AvatarResponseTest extends WebTestCase
{
    private const ENV = [
        'APP_SECRET' => 'test',
        'DEFAULT_URI' => 'http://localhost',
        'DATABASE_URL' => 'mysql://test:test@127.0.0.1:3306/test?serverVersion=8.0',
        'JWT_LEEWAY_SECONDS' => '30',
        'ALLOWED_CALLERS' => 'nexus-sharing',
        'KEYCLOAK_BASE_URL' => 'http://keycloak.invalid',
        'KEYCLOAK_REALM' => 'nexus',
        'KEYCLOAK_ADMIN_CLIENT_ID' => 'test',
        'KEYCLOAK_ADMIN_CLIENT_SECRET' => 'test',
        'OIDC_ISSUER' => TestOidc::ISSUER,
        'OIDC_JWKS_URL' => 'http://keycloak.invalid/certs',
    ];

    private const USER_SUB = 'b49d0a46-f43a-4939-9772-97f8dca33ae2';
    private const PATH = '/users/019d1f3d-ecc4-7627-a0e4-d536af883db9/avatar';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var array<string, array{mixed, mixed}> */
    private array $previousEnv = [];

    private string $dir;

    private KernelBrowser $client;

    private static ?TestOidc $oidc = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/nexus-avatar-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/u.png', base64_decode(self::PNG));

        foreach (self::ENV + ['AVATAR_STORAGE_PATH' => $this->dir] as $name => $value) {
            $this->previousEnv[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        $this->client = static::createClient();

        $user = (new User())
            ->setIdpId(self::USER_SUB)
            ->setEmail('user@example.com')
            ->setUsername('user')
            ->setRoles([])
            ->setProfilePicture('u.png');
        $repository = $this->createStub(UserRepository::class);
        $repository->method('findByIdpId')->willReturn($user);
        $repository->method('find')->willReturn($user);
        static::getContainer()->set(UserRepository::class, $repository);
        self::$oidc ??= new TestOidc();
        static::getContainer()->set(
            AccessTokenVerifier::class,
            new AccessTokenVerifier(self::$oidc, TestOidc::ISSUER, TestOidc::AUDIENCE),
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->dir . '/u.png');
        @rmdir($this->dir);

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

    public function testAnAvatarKeepsItsImageType(): void
    {
        $this->request();

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertSame(base64_decode(self::PNG), $this->client->getInternalResponse()->getContent());
    }

    public function testARevalidatedAvatarAnswers304(): void
    {
        $etag = '"' . base64_encode(hash_file('xxh128', $this->dir . '/u.png', true)) . '"';
        $this->request(['HTTP_IF_NONE_MATCH' => $etag]);

        self::assertResponseStatusCodeSame(304);
        self::assertResponseNotHasHeader('Content-Type');
    }

    /** @param array<string, string> $headers */
    private function request(array $headers = []): void
    {
        $this->client->request('GET', self::PATH, server: $headers + [
            'HTTP_X_AUTH_REQUEST_ACCESS_TOKEN' => self::$oidc->token(self::USER_SUB, ['ROLE_USER']),
            'HTTP_X_AUTH_REQUEST_USER' => self::USER_SUB,
        ]);
    }
}
