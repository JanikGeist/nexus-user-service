<?php

namespace App\Tests\Controller\User;

use App\Controller\User\UserController;
use App\Entity\User;
use App\Http\FieldValidationException;
use App\Repository\UserRepository;
use App\Service\UserService;
use PHPUnit\Framework\TestCase;
use App\Contract\IdentityProviderInterface;
use Symfony\Component\HttpFoundation\Request;

final class UserControllerTest extends TestCase
{
    use ControllerTestHelpers;

    private function controller(UserRepository $users, ?IdentityProviderInterface $idp = null): UserController
    {
        $controller = new UserController($users, $this->userService($users, $idp));
        $this->wire($controller, true);

        return $controller;
    }

    public function testListIsPageBased(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('findPage')->with('ali', 2, 10)->willReturn([
            'items' => [(new User())->setIdpId('kc')->setEmail('a@b.c')->setUsername('alice')],
            'total' => 11,
        ]);

        $response = $this->controller($users)->list(new Request(['search' => ' ali ', 'page' => '2', 'pageSize' => '10']));
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(['items', 'total', 'page', 'pageSize'], array_keys($body));
        self::assertSame([11, 2, 10], [$body['total'], $body['page'], $body['pageSize']]);
        self::assertSame('alice', $body['items'][0]['username']);
    }

    public function testListDefaultsToTheFirstPageOfTwenty(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('findPage')->with('', 1, 20)->willReturn(['items' => [], 'total' => 0]);

        $this->controller($users)->list(new Request());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badPaging(): iterable
    {
        yield 'page 0' => [['page' => '0'], 'page'];
        yield 'page not a number' => [['page' => 'x'], 'page'];
        yield 'pageSize over 100' => [['pageSize' => '101'], 'pageSize'];
        yield 'page over a million' => [['page' => '1000001'], 'page'];
        yield 'page that overflows an int' => [['page' => '99999999999999999999'], 'page'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badPaging')]
    public function testListRefusesBadPaging(array $query, string $field): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('findPage');

        try {
            $this->controller($users)->list(new Request($query));
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame($field, $e->getErrors()[0]['field']);
        }
    }

    public function testCreateRequiresUsernameEmailAndPassword(): void
    {
        $idp = $this->createMock(IdentityProviderInterface::class);
        $idp->expects(self::never())->method('createUser');

        try {
            $this->controller($this->createStub(UserRepository::class), $idp)
                ->create(self::jsonRequest('POST', ['username' => 'bob', 'first_name' => 'Bob']));
            self::fail('Expected a validation error');
        } catch (FieldValidationException $e) {
            self::assertSame(['first_name', 'email', 'password'], array_column($e->getErrors(), 'field'));
        }
    }

    public function testCreateReturns201WithTheUser(): void
    {
        $idp = $this->createStub(IdentityProviderInterface::class);
        $idp->method('createUser')->willReturn('kc-new');

        $response = $this->controller($this->createStub(UserRepository::class), $idp)->create(self::jsonRequest('POST', [
            'username' => 'bob', 'email' => 'bob@x.y', 'password' => 'Temp123!', 'firstName' => 'Bob', 'roles' => ['ROLE_USER'],
        ]));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['kc-new', 'Bob'], [self::body($response)['idpId'], self::body($response)['firstName']]);
    }

    public function testAdminPatchMayChangeRolesButNotThePassword(): void
    {
        $user = (new User())->setIdpId('kc-1')->setEmail('a@b.c')->setUsername('alice')->setRoles(['ROLE_USER']);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        $body = self::body($this->controller($users)->update('id-1', self::jsonRequest('PATCH', ['roles' => ['ROLE_USER', 'ROLE_ADMIN']])));
        self::assertSame(['ROLE_USER', 'ROLE_ADMIN'], $body['roles']);

        $this->expectException(FieldValidationException::class);
        $this->controller($users)->update('id-1', self::jsonRequest('PATCH', ['password' => 'x']));
    }
}
