<?php

namespace App\Tests\Controller\User;

use App\Controller\User\AvatarController;
use App\Entity\User;
use App\Repository\UserRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;

final class AvatarControllerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/nexus-avatar-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/u.png', 'png-bytes');
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/u.png');
        @rmdir($this->dir);
    }

    private function controller(User $user): AvatarController
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        return new AvatarController($users, $this->dir);
    }

    private function user(): User
    {
        $user = (new User())->setIdpId('kc')->setEmail('a@b.c')->setUsername('alice')->setProfilePicture('u.png');
        $user->setUpdatedAt(new \DateTimeImmutable('@1760000000'));

        return $user;
    }

    public function testCurrentVersionIsCachedPrivatelyForAYear(): void
    {
        $response = $this->controller($this->user())('id', Request::create('/users/id/avatar?v=1760000000'));

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        $cacheControl = $response->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('max-age=31536000', $cacheControl);
        self::assertStringContainsString('immutable', $cacheControl);
        self::assertNotNull($response->headers->get('ETag'));
    }

    /** @return iterable<string, array{string}> */
    public static function unversionedUrls(): iterable
    {
        yield 'no version' => ['/users/id/avatar'];
        yield 'outdated version' => ['/users/id/avatar?v=1700000000'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unversionedUrls')]
    public function testOtherUrlsAreRevalidatedEveryTime(string $url): void
    {
        $response = $this->controller($this->user())('id', Request::create($url));

        $cacheControl = $response->headers->get('Cache-Control');
        self::assertStringContainsString('no-cache', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('immutable', $cacheControl);
    }

    public function testMatchingEtagAnswers304(): void
    {
        $first = $this->controller($this->user())('id', Request::create('/users/id/avatar'));

        $request = Request::create('/users/id/avatar');
        $request->headers->set('If-None-Match', (string) $first->headers->get('ETag'));
        $second = $this->controller($this->user())('id', $request);

        self::assertSame(304, $second->getStatusCode());
    }
}
