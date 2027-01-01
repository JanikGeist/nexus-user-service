<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use App\Http\ProblemResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces JSON as the only accepted content type for request bodies,
 * and makes application/json the default Content-Type of responses. Files
 * (avatars) keep their own type.
 */
final class JsonApiListener
{
    private const BODY_METHODS = [Request::METHOD_POST, Request::METHOD_PUT, Request::METHOD_PATCH];

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 100)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!in_array($request->getMethod(), self::BODY_METHODS, true)) {
            return;
        }

        if ($request->getContent() === '') {
            return;
        }

        $contentType = $request->headers->get('Content-Type', '');
        if (!str_contains($contentType, 'application/json')) {
            $event->setResponse(new ProblemResponse(
                Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
                'Content-Type must be application/json',
                $request,
            ));
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: 0)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        // A file's type is only worked out in prepare(), which may run after this.
        if ($response instanceof BinaryFileResponse) {
            return;
        }

        if (!$response->headers->has('Content-Type')) {
            $response->headers->set('Content-Type', 'application/json');
        }
    }
}
