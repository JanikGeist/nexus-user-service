<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Http\FieldValidationException;
use App\Http\ProblemResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Turns every exception into an RFC 9457 Problem Details response. 4xx keep
 * the exception's message as `detail`; 5xx get a generic one and are logged,
 * because their message may carry internals.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
final class JsonExceptionListener
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();
        $headers = [];

        if ($throwable instanceof MethodNotAllowedHttpException) {
            // Symfony's message names the internal route URL; say it plainly instead.
            $status = Response::HTTP_METHOD_NOT_ALLOWED;
            $headers = $throwable->getHeaders();
            $detail = sprintf('%s is not allowed here (allowed: %s)', $event->getRequest()->getMethod(), $headers['Allow'] ?? '');
        } elseif ($throwable instanceof HttpExceptionInterface) {
            $status = $throwable->getStatusCode();
            $detail = $throwable->getMessage();
            // Allow, Retry-After and similar belong on the response.
            $headers = $throwable->getHeaders();
        } elseif ($throwable instanceof AccessDeniedException) {
            $status = Response::HTTP_FORBIDDEN;
            $detail = 'Access denied';
        } else {
            $status = Response::HTTP_INTERNAL_SERVER_ERROR;
            $detail = '';
        }

        if ($status >= 500) {
            $this->logger->error('{status} on {path}: {message}', [
                'status' => $status,
                'path' => $event->getRequest()->getPathInfo(),
                'message' => $throwable->getMessage(),
                'exception' => $throwable,
            ]);
            $detail = in_array($status, [502, 503, 504], true)
                ? 'The service is temporarily unavailable. Please try again.'
                : 'Something went wrong on our side. Please try again.';
        }

        $extensions = $throwable instanceof FieldValidationException
            ? ['errors' => $throwable->getErrors()]
            : [];

        $response = new ProblemResponse($status, $detail, $event->getRequest(), extensions: $extensions);
        $response->headers->add($headers);
        $event->setResponse($response);
    }
}
