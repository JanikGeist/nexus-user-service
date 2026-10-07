<?php

namespace App\Tests\Controller\User;

use App\Contract\IdentityProviderInterface;
use App\Messaging\EventOutbox;
use App\Repository\UserRepository;
use App\Service\UserService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** Shared set-up for controller unit tests: no kernel, json() falls back to a plain JsonResponse. */
trait ControllerTestHelpers
{
    private function wire(AbstractController $controller, bool $isAdmin = false): void
    {
        /** @var TestCase $this */
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn($isAdmin);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id) => $id === 'security.authorization_checker');
        $container->method('get')->willReturn($checker);
        $controller->setContainer($container);
    }

    private function userService(?UserRepository $users = null, ?IdentityProviderInterface $idp = null): UserService
    {
        $em = $this->createStub(EntityManagerInterface::class);

        return new UserService(
            $users ?? $this->createStub(UserRepository::class),
            $em,
            $idp ?? $this->createStub(IdentityProviderInterface::class),
            sys_get_temp_dir() . '/nexus-test-avatars',
            new EventOutbox($em, new MockClock('2026-10-07 12:00:00')),
        );
    }

    private static function jsonRequest(string $method, array $body): Request
    {
        return Request::create('/x', $method, content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private static function body(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
