<?php

namespace App\Tests\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\UserProvisioner;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class UserProvisionerTest extends TestCase
{
    public function testReturnsExistingUserWithoutPersisting(): void
    {
        $existing = (new User())
            ->setIdpId('kc-sub-1')
            ->setEmail('alice@example.com')
            ->setUsername('alice')
            ->setRoles([]);

        $repository = $this->createStub(UserRepository::class);
        $repository->method('findByIdpId')->willReturn($existing);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $provisioner = new UserProvisioner($repository, $entityManager);
        $user = $provisioner->findOrCreate('kc-sub-1', 'alice', 'alice@example.com');

        self::assertSame($existing, $user);
    }

    public function testCreatesAndPersistsNewUser(): void
    {
        $repository = $this->createStub(UserRepository::class);
        $repository->method('findByIdpId')->willReturn(null);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')
            ->with(self::callback(
                fn (User $u) => $u->getIdpId() === 'kc-sub-2'
                    && $u->getEmail() === 'bob@example.com'
                    && $u->getUsername() === 'bob',
            ));
        $entityManager->expects(self::once())->method('flush');

        $provisioner = new UserProvisioner($repository, $entityManager);
        $user = $provisioner->findOrCreate('kc-sub-2', 'bob', 'bob@example.com');

        self::assertSame('kc-sub-2', $user->getIdpId());
        self::assertSame([], $user->getRoles());
    }

    public function testReturnsTheRaceWinnersRecordOnAUniqueViolation(): void
    {
        $winner = (new User())->setIdpId('kc-sub-3')->setEmail('c@example.com')->setUsername('carol');
        $repository = $this->createStub(UserRepository::class);
        $repository->method('findByIdpId')->willReturnOnConsecutiveCalls(null, $winner);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException($this->uniqueViolation());

        $provisioner = new UserProvisioner($repository, $entityManager);

        self::assertSame($winner, $provisioner->findOrCreate('kc-sub-3', 'carol', 'c@example.com'));
    }

    public function testAnswersConflictWhenAnotherAccountHoldsTheUsername(): void
    {
        // Another record holds the username: there is no record for this sub to fall back to.
        $repository = $this->createStub(UserRepository::class);
        $repository->method('findByIdpId')->willReturn(null);
        $violation = $this->uniqueViolation();
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException($violation);

        $provisioner = new UserProvisioner($repository, $entityManager);

        try {
            $provisioner->findOrCreate('kc-sub-4', 'carol', 'd@example.com');
            self::fail('Expected a conflict');
        } catch (ConflictHttpException $e) {
            self::assertSame(409, $e->getStatusCode());
            self::assertSame($violation, $e->getPrevious());
        }
    }

    private function uniqueViolation(): UniqueConstraintViolationException
    {
        return new UniqueConstraintViolationException(
            $this->createStub(\Doctrine\DBAL\Driver\Exception::class),
            null,
        );
    }
}
