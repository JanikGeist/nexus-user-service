<?php

namespace App\Tests\Routing;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\RouterInterface;

/** The update routes are PATCH (partial update); PUT must not route anywhere. */
final class RoutingTest extends KernelTestCase
{
    private function router(string $method): RouterInterface
    {
        self::bootKernel();
        /** @var RouterInterface $router */
        $router = self::getContainer()->get('router');
        $router->getContext()->setMethod($method);

        return $router;
    }

    /** @return iterable<string, array{string, string}> */
    public static function updateRoutes(): iterable
    {
        yield '/me' => ['/me', 'nexus_user_me_update'];
        yield '/users/{id}' => ['/users/0198f0a0-0000-7000-8000-000000000001', 'nexus_user_update'];
        yield '/service-entries/{id}' => ['/service-entries/3', 'nexus_service_entries_update'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('updateRoutes')]
    public function testPatchIsRouted(string $path, string $route): void
    {
        self::assertSame($route, $this->router('PATCH')->match($path)['_route']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('updateRoutes')]
    public function testPutIsNotAllowed(string $path, string $route): void
    {
        try {
            $this->router('PUT')->match($path);
            self::fail('PUT should not be routed');
        } catch (MethodNotAllowedException $e) {
            self::assertContains('PATCH', $e->getAllowedMethods());
            self::assertNotContains('PUT', $e->getAllowedMethods());
        }
    }

    public function testMeServicesIsRouted(): void
    {
        self::assertSame('nexus_user_me_services', $this->router('GET')->match('/me/services')['_route']);
    }
}
