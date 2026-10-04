<?php

namespace App\Tests\Command;

use App\Command\BootstrapAdminCommand;
use App\Contract\IdentityProviderInterface;
use App\Entity\User;
use App\Repository\RoleRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BootstrapAdminCommandTest extends TestCase
{
    private const OPTIONS = [
        '--keycloak-id' => 'kc-admin',
        '--email' => 'admin@nexus.test',
        '--username' => 'admin',
    ];

    private function tester(IdentityProviderInterface $idp, EntityManagerInterface $em): CommandTester
    {
        return new CommandTester(new BootstrapAdminCommand(
            $em,
            $this->createStub(RoleRepository::class),
            $this->createStub(UserRepository::class),
            $idp,
        ));
    }

    public function testFailsWithoutWritingWhenRolesAreMissingInKeycloak(): void
    {
        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->method('listRoles')->willReturn([['id' => '1', 'name' => 'ROLE_USER', 'description' => null]]);
        $idp->expects($this->never())->method('syncRoles');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('persist');
        $em->expects($this->never())->method('flush');

        $tester = $this->tester($idp, $em);
        $status = $tester->execute(self::OPTIONS);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('ROLE_ADMIN', $tester->getDisplay());
        $this->assertStringContainsString('Keycloak admin console', $tester->getDisplay());
    }

    public function testCreatesTheAdminWhenRolesExistInKeycloak(): void
    {
        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->method('listRoles')->willReturn([
            ['id' => '1', 'name' => 'ROLE_ADMIN', 'description' => null],
            ['id' => '2', 'name' => 'ROLE_USER', 'description' => null],
        ]);
        $idp->expects($this->once())->method('syncRoles')->with('kc-admin', ['ROLE_ADMIN', 'ROLE_USER']);

        $persisted = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $status = $this->tester($idp, $em)->execute(self::OPTIONS);

        $this->assertSame(Command::SUCCESS, $status);
        $users = array_values(array_filter($persisted, fn (object $e) => $e instanceof User));
        $this->assertCount(1, $users);
        $this->assertSame('kc-admin', $users[0]->getIdpId());
    }
}
