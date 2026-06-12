<?php

namespace App\Tests\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\UserProvisioner;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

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
}
