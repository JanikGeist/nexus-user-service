<?php

namespace App\Tests\EventListener;

use App\EventListener\JsonApiListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

final class JsonApiListenerTest extends TestCase
{
    public function testRefusesANonJsonBodyWithAProblem(): void
    {
        $request = Request::create('/me', 'PATCH', content: 'first_name=x');
        $request->headers->set('Content-Type', 'application/x-www-form-urlencoded');
        $event = new RequestEvent(
            $this->createStub(KernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        (new JsonApiListener())->onRequest($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(415, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Content-Type must be application/json', $body['detail']);
        self::assertSame(415, $body['status']);
    }
}
