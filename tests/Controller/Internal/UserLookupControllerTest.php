<?php

namespace App\Tests\Controller\Internal;

use App\Controller\Internal\UserLookupController;
use App\Entity\User;
use App\Repository\UserRepository;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class UserLookupControllerTest extends TestCase
{
    private function controllerFor(?User $user): UserLookupController
    {
        $repository = $this->createStub(UserRepository::class);
        $repository->method('findByUsername')->willReturn($user);

        $controller = new UserLookupController($repository);

        // AbstractController::json() consults the container for a serializer and
        // falls back to a plain JsonResponse when there isn't one, so a stub that
        // simply has nothing is enough to exercise the controller in isolation.
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        $controller->setContainer($container);

        return $controller;
    }

    /**
     * The contract other services depend on: the id returned here is the
     * Keycloak sub, never the local Doctrine row id. Returning the local id
     * silently broke sharing platform-wide — shares were created successfully
     * but the grantee_user_id could never match the grantee's session.
     */
    public function testReturnsTheKeycloakSubNotTheLocalId(): void
    {
        $user = (new User())
            ->setIdpId('cd816a5e-d519-4009-b111-ae5893144cf4')
            ->setEmail('admin@example.com')
            ->setUsername('admin')
            ->setRoles([]);

        $response = ($this->controllerFor($user))(new Request(['username' => 'admin']));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame('cd816a5e-d519-4009-b111-ae5893144cf4', $payload['id']);
        self::assertSame('admin', $payload['username']);
    }

    public function testNeverLeaksTheLocalRowId(): void
    {
        $user = (new User())
            ->setIdpId('kc-sub-1')
            ->setEmail('alice@example.com')
            ->setUsername('alice')
            ->setRoles([]);

        $response = ($this->controllerFor($user))(new Request(['username' => 'alice']));
        $payload = json_decode((string) $response->getContent(), true);

        // A fresh entity has no local id yet; the point is that the response is
        // built from the sub, so it must not carry a null/blank id through.
        self::assertSame('kc-sub-1', $payload['id']);
        self::assertNotSame((string) $user->getId(), $payload['id']);
    }

    public function testRejectsAMissingUsername(): void
    {
        $this->expectException(BadRequestHttpException::class);
        ($this->controllerFor(null))(new Request());
    }

    public function testReportsAnUnknownUsernameAsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);
        ($this->controllerFor(null))(new Request(['username' => 'nobody']));
    }
}
