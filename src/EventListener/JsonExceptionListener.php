<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
final class JsonExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();

        if ($throwable instanceof HttpExceptionInterface) {
            $status = $throwable->getStatusCode();
            $message = $throwable->getMessage() ?: (Response::$statusTexts[$status] ?? 'Error');
        } elseif ($throwable instanceof AccessDeniedException) {
            $status = Response::HTTP_FORBIDDEN;
            $message = 'Access denied';
        } else {
            $status = Response::HTTP_INTERNAL_SERVER_ERROR;
            $message = 'Internal server error';
        }

        $event->setResponse(new JsonResponse(['error' => $message], $status));
    }
}
