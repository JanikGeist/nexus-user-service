<?php

namespace App\Tests\Controller\User;

use App\Controller\User\MeController;
use App\Entity\ServiceEntry;
use App\Entity\User;
use App\Http\FieldValidationException;
use App\Repository\ServiceEntryRepository;
use App\Repository\UserRepository;
use App\Security\ForwardedIdentity;
use App\Service\UserProvisioner;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class MeControllerTest extends TestCase
{
    use ControllerTestHelpers;

    private User $user;
    private ForwardedIdentity $identity;

    protected function setUp(): void
    {
        $this->user = (new User())->setIdpId('kc-1')->setEmail('a@b.c')->setUsername('alice')
            ->setFirstName('Alice')->setAge(30)->setRoles(['ROLE_USER']);
        $this->identity = new ForwardedIdentity('kc-1', 'alice', 'a@b.c', ['ROLE_USER']);
    }

    private function controller(?ServiceEntryRepository $entries = null): MeController
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('findByIdpId')->willReturn($this->user);

        $controller = new MeController(
            $users,
            $entries ?? $this->createStub(ServiceEntryRepository::class),
            $this->userService($users),
            new UserProvisioner($users, $this->createStub(EntityManagerInterface::class)),
        );
        $this->wire($controller);

        return $controller;
    }

    public function testGetMeIsTheBareUser(): void
    {
        $body = self::body(($this->controller())($this->identity));

        self::assertSame('alice', $body['username']);
        self::assertSame('kc-1', $body['idpId']);
        self::assertArrayNotHasKey('user', $body);
        self::assertArrayNotHasKey('services', $body);
    }

    public function testServicesAreTheCardsTheCallersRolesAllow(): void
    {
        $entries = $this->createMock(ServiceEntryRepository::class);
        $entries->expects(self::once())->method('findAccessibleByRoles')->with(['ROLE_USER'])->willReturn([
            (new ServiceEntry())->setSlug('todos')->setLabel('Todos')->setMinRole('ROLE_USER')->setUrl('/todos'),
        ]);

        $body = self::body($this->controller($entries)->services($this->identity));

        self::assertSame([['slug' => 'todos', 'label' => 'Todos', 'healthUrl' => null, 'url' => '/todos']], $body['items']);
    }

    public function testPatchChangesOnlyTheSentFieldsAndNullClears(): void
    {
        $body = self::body($this->controller()->update($this->identity, self::jsonRequest('PATCH', ['age' => null, 'lastName' => 'Smith'])));

        self::assertNull($body['age']);
        self::assertSame('Smith', $body['lastName']);
        self::assertSame('Alice', $body['firstName']);
        self::assertSame('a@b.c', $body['email']);
    }

    public function testPatchRefusesRolesAndUsername(): void
    {
        try {
            $this->controller()->update($this->identity, self::jsonRequest('PATCH', ['roles' => ['ROLE_ADMIN'], 'username' => 'root']));
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame(['roles', 'username'], array_column($e->getErrors(), 'field'));
        }
        self::assertSame(['ROLE_USER'], $this->user->getRoles());
        self::assertSame('alice', $this->user->getUsername());
    }
}
