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
use App\Http\FieldValidationException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class UserServiceTest extends TestCase
{
    private function makeService(
        ?IdentityProviderInterface $idp = null,
        ?EntityManagerInterface $em = null,
        ?UserRepository $users = null,
    ): UserService {
        $em ??= $this->createStub(EntityManagerInterface::class);

        return new UserService(
            $users ?? $this->createStub(UserRepository::class),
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
            'firstName' => 'Bob',
            'lastName' => 'Smith',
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
        $this->expectExceptionMessageMatches('/firstName/');

        $this->makeService()->updateUser($this->makeUser(), ['firstName' => 123]);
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

        try {
            $this->makeService($idp)->updateUser($user, ['roles' => ['ROLE_USER', 'SOME_NEW_ROLE']]);
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame([['field' => 'roles[1]', 'message' => 'each role must start with ROLE_']], $e->getErrors());
        }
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

        $this->makeService($idp)->updateUser($user, ['firstName' => 'Alice', 'lastName' => 'Smith']);
    }

    public function testSelfUpdateAppliesItsFields(): void
    {
        $user = $this->makeUser();

        $this->makeService()->selfUpdate($user, ['firstName' => 'Alice', 'age' => 30]);

        self::assertSame('Alice', $user->getFirstName());
        self::assertSame(30, $user->getAge());
    }

    public function testSelfUpdateRefusesRolesAndUsername(): void
    {
        $user = $this->makeUser()->setRoles(['ROLE_USER']);

        try {
            $this->makeService()->selfUpdate($user, [
                'firstName' => 'Alice',
                'roles' => ['ROLE_ADMIN'],
                'username' => 'hacked',
            ]);
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame(['roles', 'username'], array_column($e->getErrors(), 'field'));
        }

        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertSame('alice', $user->getUsername());
        self::assertNull($user->getFirstName());
    }

    public function testValidationReportsEveryInvalidField(): void
    {
        try {
            $this->makeService()->updateUser($this->makeUser(), ['email' => 'nope', 'age' => -1, 'lastName' => 5]);
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame(['email', 'lastName', 'age'], array_column($e->getErrors(), 'field'));
            self::assertSame('3 fields are invalid', $e->getMessage());
        }
    }

    public function testHandleAvatarUploadRejectsInvalidMimeType(): void
    {
        $user = $this->makeUser();

        $file = $this->createStub(UploadedFile::class);
        $file->method('getMimeType')->willReturn('application/pdf');

        $this->expectException(BadRequestHttpException::class);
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

    public function testEveryAvatarUploadGetsANewVersionEvenWithinOneSecond(): void
    {
        $user = $this->makeUser();
        $user->setUpdatedAt(new \DateTimeImmutable('+1 hour'));
        $before = $user->getAvatarVersion();

        $file = $this->createStub(UploadedFile::class);
        $file->method('getMimeType')->willReturn('image/png');
        $file->method('guessExtension')->willReturn('png');

        $this->makeService()->handleAvatarUpload($user, $file);
        $first = $user->getAvatarVersion();
        $this->makeService()->handleAvatarUpload($user, $file);

        self::assertSame((int) $before + 1, (int) $first);
        self::assertSame((int) $first + 1, (int) $user->getAvatarVersion());
    }

    public function testNullClearsANullableFieldAndAbsentLeavesItAlone(): void
    {
        $user = $this->makeUser()->setFirstName('Alice')->setLastName('Smith')->setAge(30);

        $this->makeService()->updateUser($user, ['age' => null]);

        self::assertNull($user->getAge());
        self::assertSame('Alice', $user->getFirstName());
        self::assertSame('Smith', $user->getLastName());
    }

    public function testClearingANameClearsItInKeycloakToo(): void
    {
        $user = $this->makeUser()->setFirstName('Alice')->setLastName('Smith');

        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::once())
            ->method('updateUser')
            ->with('kc-id', self::callback(fn (IdpUpdateUserRequest $r) =>
                $r->firstName === '' && $r->lastName === null && $r->email === null
            ));

        $this->makeService($idp)->updateUser($user, ['firstName' => null]);

        self::assertNull($user->getFirstName());
    }

    public function testCreateUserRefusesATakenUsernameBeforeCallingIdp(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('findByUsername')->willReturn($this->makeUser());
        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::never())->method('createUser');

        $this->expectException(ConflictHttpException::class);

        $this->makeService($idp, null, $users)->createUser([
            'username' => 'alice',
            'email' => 'other@test.com',
            'password' => 'Temp123!',
        ]);
    }

    public function testUpdateUserRefusesAnotherUsersUsername(): void
    {
        $other = (new User())->setIdpId('kc-other')->setEmail('b@x.com')->setUsername('bob');
        $users = $this->createStub(UserRepository::class);
        $users->method('findByUsername')->willReturn($other);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');
        $user = $this->makeUser();

        try {
            $this->makeService(null, $em, $users)->updateUser($user, ['username' => 'bob']);
            self::fail('Expected a conflict');
        } catch (ConflictHttpException) {
            self::assertSame('alice', $user->getUsername());
        }
    }

    public function testUpdateUserMayChangeTheCaseOfItsOwnUsername(): void
    {
        $user = $this->makeUser();
        $users = $this->createStub(UserRepository::class);
        // The column's collation is case-insensitive: the lookup finds the user itself.
        $users->method('findByUsername')->willReturn($user);

        $this->makeService(null, null, $users)->updateUser($user, ['username' => 'Alice']);

        self::assertSame('Alice', $user->getUsername());
    }
}
