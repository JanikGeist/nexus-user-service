<?php

namespace App\Tests\Controller\User;

use App\Controller\User\UserController;
use App\Entity\User;
use App\Http\FieldValidationException;
use App\Repository\UserRepository;
use App\Service\UserService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

final class UserControllerTest extends TestCase
{
    private function controller(UserRepository $users): UserController
    {
        // The list action never touches the (final) service, so it is built without its dependencies.
        $service = (new \ReflectionClass(UserService::class))->newInstanceWithoutConstructor();
        $controller = new UserController($users, $service);
        // AbstractController::json() falls back to a plain JsonResponse without a serializer.
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        $controller->setContainer($container);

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
}
