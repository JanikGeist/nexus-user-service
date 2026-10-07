<?php

namespace App\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;

/**
 * The update routes are PATCH (partial update); PUT must not route anywhere.
 * Matches against the controllers' own #[Route] attributes, without booting
 * the kernel (CI runs with an empty .env).
 */
final class RoutingTest extends TestCase
{
    private function router(string $method): UrlMatcher
    {
        $loader = new AttributeDirectoryLoader(new FileLocator(), new AttributeRouteControllerLoader());
        $routes = $loader->load(__DIR__ . '/../../src/Controller', 'attribute');

        return new UrlMatcher($routes, new RequestContext(method: $method));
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
