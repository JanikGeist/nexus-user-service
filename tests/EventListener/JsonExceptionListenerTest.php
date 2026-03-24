<?php

namespace App\Tests\EventListener;

use App\EventListener\JsonExceptionListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

final class JsonExceptionListenerTest extends TestCase
{
    private function dispatchException(\Throwable $throwable): ExceptionEvent
    {
        $kernel = $this->createStub(KernelInterface::class);
        $event = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, $throwable);
        (new JsonExceptionListener())($event);
        return $event;
    }

    public function testReturns404ForNotFound(): void
    {
        $event = $this->dispatchException(new NotFoundHttpException('Route not found'));

        $response = $event->getResponse();
        self::assertSame(404, $response->getStatusCode());
        self::assertJson($response->getContent());
        self::assertStringContainsString('error', $response->getContent());
    }

    public function testReturns403ForAccessDenied(): void
    {
        $event = $this->dispatchException(new AccessDeniedHttpException());

        self::assertSame(403, $event->getResponse()->getStatusCode());
    }

    public function testReturns500ForUnexpectedException(): void
    {
        $event = $this->dispatchException(new \RuntimeException('Something broke'));

        $response = $event->getResponse();
        self::assertSame(500, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        self::assertSame('Internal server error', $body['error']);
    }

    public function testResponseIsJson(): void
    {
        $event = $this->dispatchException(new NotFoundHttpException());

        self::assertSame('application/json', $event->getResponse()->headers->get('Content-Type'));
    }
}
