<?php

namespace App\Tests\Service;

use App\Contract\IdentityProviderInterface;
use App\Contract\IdpCreateUserRequest;
use App\Contract\IdpUpdateUserRequest;
use App\Entity\OutboxMessage;
use App\Entity\User;
use App\Messaging\EventOutbox;
use App\Repository\UserRepository;
use App\Service\UserService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class UserServiceTest extends TestCase
{
    private function makeService(
        ?IdentityProviderInterface $idp = null,
        ?EntityManagerInterface $em = null,
    ): UserService {
        $em ??= $this->createStub(EntityManagerInterface::class);

        return new UserService(
            $this->createStub(UserRepository::class),
            $em,
            $idp ?? $this->createStub(IdentityProviderInterface::class),
            sys_get_temp_dir() . '/nexus-test-avatars',
            new EventOutbox($em, new MockClock('2026-09-30 12:00:00')),
        );
    }

    private function makeUser(): User
    {
        return (new User())->setIdpId('kc-id')->setEmail('x@x.com')->setUsername('alice');
    }

    public function testCreateUserCallsIdpAndPersists(): void
    {
        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::once())
            ->method('createUser')
            ->with(self::callback(fn (IdpCreateUserRequest $r) =>
                $r->username === 'bob' &&
                $r->email === 'bob@test.com' &&
                $r->temporaryPassword === 'Temp123!'
            ))
            ->willReturn('keycloak-uuid-123');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())->method('flush');

        $user = $this->makeService($idp, $em)->createUser([
            'username' => 'bob',
            'email' => 'bob@test.com',
            'password' => 'Temp123!',
        ]);

        self::assertSame('keycloak-uuid-123', $user->getIdpId());
        self::assertSame('bob', $user->getUsername());
        self::assertSame('bob@test.com', $user->getEmail());
    }

    public function testCreateUserThrowsOnMissingRequiredField(): void
    {
        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::never())->method('createUser');

        $this->expectException(BadRequestHttpException::class);

        $this->makeService($idp)->createUser(['username' => 'bob', 'email' => 'bob@test.com']);
    }

    public function testCreateUserPassesOptionalFields(): void
    {
        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::once())
            ->method('createUser')
            ->with(self::callback(fn (IdpCreateUserRequest $r) =>
                $r->firstName === 'Bob' && $r->lastName === 'Smith'
            ))
            ->willReturn('kc-id');

        $user = $this->makeService($idp)->createUser([
            'username' => 'bob',
            'email' => 'bob@test.com',
            'password' => 'Temp123!',
            'first_name' => 'Bob',
            'last_name' => 'Smith',
        ]);

        self::assertSame('Bob', $user->getFirstName());
        self::assertSame('Smith', $user->getLastName());
    }

    public function testDeleteUserCallsIdpThenRemoves(): void
    {
        $user = $this->makeUser();

        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::once())->method('deleteUser')->with('kc-id');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('remove')->with($user);
        $em->expects(self::once())->method('persist')->with(self::isInstanceOf(OutboxMessage::class));
        $em->expects(self::once())->method('flush');

        $this->makeService($idp, $em)->deleteUser($user);
    }

    public function testDeleteUserRecordsUserDeletedInTheSameFlush(): void
    {
        $user = $this->makeUser();
        $order = [];
        $persisted = null;

        $idp = $this->createStub(IdentityProviderInterface::class);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('remove')->willReturnCallback(function () use (&$order): void { $order[] = 'remove'; });
        $em->method('persist')->willReturnCallback(function (object $o) use (&$order, &$persisted): void {
            $order[] = 'persist';
            $persisted = $o;
        });
        $em->method('flush')->willReturnCallback(function () use (&$order): void { $order[] = 'flush'; });

        $this->makeService($idp, $em)->deleteUser($user);

        self::assertSame(['remove', 'persist', 'flush'], $order);
        self::assertInstanceOf(OutboxMessage::class, $persisted);
        self::assertSame('user.user.deleted', $persisted->getRoutingKey());
        $envelope = json_decode($persisted->getPayload(), true);
        self::assertSame(['userId' => 'kc-id'], $envelope['data']);
    }

    public function testDeleteUserRecordsNothingWhenKeycloakFails(): void
    {
        $idp = $this->createStub(IdentityProviderInterface::class);
        $idp->method('deleteUser')->willThrowException(new \RuntimeException('keycloak down'));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        $this->expectException(\RuntimeException::class);
        $this->makeService($idp, $em)->deleteUser($this->makeUser());
    }

    public function testUpdateUserRejectsInvalidAgeType(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessageMatches('/age/');

        $this->makeService()->updateUser($this->makeUser(), ['age' => 'vce']);
    }

    public function testUpdateUserRejectsNegativeAge(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessageMatches('/age/');

        $this->makeService()->updateUser($this->makeUser(), ['age' => -1]);
    }

    public function testUpdateUserRejectsInvalidEmail(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessageMatches('/email/');

        $this->makeService()->updateUser($this->makeUser(), ['email' => 'not-an-email']);
    }

    public function testUpdateUserRejectsNonStringFirstName(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessageMatches('/first_name/');

        $this->makeService()->updateUser($this->makeUser(), ['first_name' => 123]);
    }

    public function testUpdateUserWithRolesCallsSyncRoles(): void
    {
        $user = $this->makeUser()->setRoles(['ROLE_USER']);

        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::never())->method('updateUser');
        $idp->expects(self::once())
            ->method('syncRoles')
            ->with('kc-id', ['ROLE_USER', 'ROLE_ADMIN']);

        $this->makeService($idp)->updateUser($user, ['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
    }

    public function testUpdateUserRejectsInvalidRolePrefix(): void
    {
        $user = $this->makeUser();

        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::never())->method('syncRoles');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessageMatches('/SOME_NEW_ROLE/');

        $this->makeService($idp)->updateUser($user, ['roles' => ['ROLE_USER', 'SOME_NEW_ROLE']]);
    }

    public function testUpdateUserWithoutRoleChangeDoesNotCallSyncRoles(): void
    {
        $user = $this->makeUser()->setAge(25);

        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::never())->method('syncRoles');

        $this->makeService($idp)->updateUser($user, ['age' => 30]);
    }

    public function testUpdateUserWithEmailChangeSyncsToIdp(): void
    {
        $user = $this->makeUser();

        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::once())
            ->method('updateUser')
            ->with('kc-id', self::callback(fn (IdpUpdateUserRequest $r) => $r->email === 'new@test.com'));

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $this->makeService($idp, $em)->updateUser($user, ['email' => 'new@test.com']);

        self::assertSame('new@test.com', $user->getEmail());
    }

    public function testUpdateUserWithoutIdpFieldsDoesNotCallIdp(): void
    {
        $user = $this->makeUser()->setAge(25);

        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::never())->method('updateUser');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $this->makeService($idp, $em)->updateUser($user, ['age' => 30]);

        self::assertSame(30, $user->getAge());
    }

    public function testUpdateUserSyncsFirstAndLastNameToIdp(): void
    {
        $user = $this->makeUser();

        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::once())
            ->method('updateUser')
            ->with('kc-id', self::callback(fn (IdpUpdateUserRequest $r) =>
                $r->firstName === 'Alice' && $r->lastName === 'Smith' && $r->email === null
            ));

        $this->makeService($idp)->updateUser($user, ['first_name' => 'Alice', 'last_name' => 'Smith']);
    }

    public function testSelfUpdateOnlyAllowsPermittedFields(): void
    {
        $user = $this->makeUser()->setRoles(['ROLE_USER']);

        // first_name change triggers an idp update, which is fine — but roles/username must not change
        $idp = $this->createStub(IdentityProviderInterface::class);
        $em = $this->createStub(EntityManagerInterface::class);

        $this->makeService($idp, $em)->selfUpdate($user, [
            'first_name' => 'Alice',
            'roles' => ['ROLE_ADMIN'],
            'username' => 'hacked',
        ], null);

        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertSame('alice', $user->getUsername());
        self::assertSame('Alice', $user->getFirstName());
    }

    public function testHandleAvatarUploadRejectsInvalidMimeType(): void
    {
        $user = $this->makeUser();

        $file = $this->createStub(UploadedFile::class);
        $file->method('getMimeType')->willReturn('application/pdf');

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->expectExceptionMessageMatches('/Invalid avatar type/');

        $this->makeService()->handleAvatarUpload($user, $file);
    }

    public function testHandleAvatarUploadAcceptsValidMimeType(): void
    {
        $user = $this->makeUser();

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $file = $this->createMock(UploadedFile::class);
        $file->method('getMimeType')->willReturn('image/jpeg');
        $file->method('guessExtension')->willReturn('jpg');
        $file->expects(self::once())->method('move');

        $this->makeService(em: $em)->handleAvatarUpload($user, $file);

        self::assertNotNull($user->getProfilePicture());
        self::assertStringEndsWith('.jpg', $user->getProfilePicture());
    }
}
