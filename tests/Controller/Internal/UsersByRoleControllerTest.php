<?php

namespace App\Tests\Controller\Internal;

use App\Controller\Internal\UsersByRoleController;
use App\Entity\Role;
use App\Entity\User;
use App\Repository\RoleRepository;
use App\Repository\UserRepository;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class UsersByRoleControllerTest extends TestCase
{
    /** Same hierarchy as config/packages/security.yaml. */
    private const HIERARCHY = ['ROLE_ADMIN' => ['ROLE_USER']];

    /**
     * @param  User[]   $users
     * @param  string[] $registry role names in the Role registry
     */
    private function controllerFor(UserRepository $users, array $registry = ['ROLE_USER', 'ROLE_ADMIN']): UsersByRoleController
    {
        $roleRepository = $this->createStub(RoleRepository::class);
        $roleRepository->method('findAll')->willReturn(array_map(
            static fn (string $name) => (new Role())->setName($name),
            $registry,
        ));

        $controller = new UsersByRoleController($users, $roleRepository, new RoleHierarchy(self::HIERARCHY));

        // AbstractController::json() falls back to a plain JsonResponse when the
        // container has no serializer.
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        $controller->setContainer($container);

        return $controller;
    }

    /** @return string[] the roles the controller asked the repository for */
    private function queriedRolesFor(string $query, array $registry = ['ROLE_USER', 'ROLE_ADMIN']): array
    {
        $queried = [];
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('findByRoles')
            ->willReturnCallback(static function (array $roles) use (&$queried) {
                $queried = $roles;
                return [];
            });

        ($this->controllerFor($users, $registry))(new Request(['roles' => $query]));

        sort($queried);
        return $queried;
    }

    public function testRoleUserAlsoMatchesUsersStoredWithOnlyRoleAdmin(): void
    {
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $this->queriedRolesFor('ROLE_USER'));
    }

    public function testRoleAdminDoesNotWidenToRoleUser(): void
    {
        self::assertSame(['ROLE_ADMIN'], $this->queriedRolesFor('ROLE_ADMIN'));
    }

    public function testRoleOutsideTheRegistryIsStillMatchedExactly(): void
    {
        self::assertSame(['ROLE_PLANNER'], $this->queriedRolesFor('ROLE_PLANNER'));
    }

    public function testReturnsTheKeycloakSubNotTheLocalId(): void
    {
        $admin = (new User())
            ->setIdpId('cd816a5e-d519-4009-b111-ae5893144cf4')
            ->setEmail('admin@example.com')
            ->setUsername('admin')
            ->setRoles(['ROLE_ADMIN']);

        $users = $this->createStub(UserRepository::class);
        $users->method('findByRoles')->willReturn([$admin]);

        $response = ($this->controllerFor($users))(new Request(['roles' => 'ROLE_USER']));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame([[
            'id'       => 'cd816a5e-d519-4009-b111-ae5893144cf4',
            'email'    => 'admin@example.com',
            'username' => 'admin',
        ]], $payload);
    }

    public function testRejectsARequestWithoutRoles(): void
    {
        $this->expectException(BadRequestHttpException::class);

        ($this->controllerFor($this->createStub(UserRepository::class)))(new Request());
    }
}
