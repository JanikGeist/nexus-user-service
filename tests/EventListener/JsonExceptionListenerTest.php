<?php

namespace App\Tests\EventListener;

use App\EventListener\JsonExceptionListener;
use App\Http\FieldValidationException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;

final class JsonExceptionListenerTest extends TestCase
{
    private function dispatchException(
        \Throwable $throwable,
        ?Request $request = null,
        ?LoggerInterface $logger = null,
    ): Response {
        $kernel = $this->createStub(KernelInterface::class);
        $event = new ExceptionEvent(
            $kernel,
            $request ?? Request::create('/users/42'),
            HttpKernelInterface::MAIN_REQUEST,
            $throwable,
        );
        (new JsonExceptionListener($logger ?? new NullLogger()))($event);

        $response = $event->getResponse();
        self::assertNotNull($response);

        return $response;
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testNotFoundIsAProblemWithTheMessageAsDetail(): void
    {
        $response = $this->dispatchException(new NotFoundHttpException('User "42" not found'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Not Found',
            'status' => 404,
            'detail' => 'User "42" not found',
            'instance' => '/users/42',
        ], self::body($response));
    }

    public function testInstanceIncludesTheStrippedPrefix(): void
    {
        $request = Request::create('/me');
        $request->headers->set('X-Forwarded-Prefix', '/api/user');

        $response = $this->dispatchException(new NotFoundHttpException('x'), $request);

        self::assertSame('/api/user/me', self::body($response)['instance']);
    }

    public function testFallsBackToTheStatusPhraseWithoutAMessage(): void
    {
        $response = $this->dispatchException(new AccessDeniedHttpException());

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('Forbidden', self::body($response)['detail']);
    }

    public function testHidesAndLogsAnUnexpectedException(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $response = $this->dispatchException(new \RuntimeException('SQLSTATE[HY000] secret'), null, $logger);

        self::assertSame(500, $response->getStatusCode());
        $body = self::body($response);
        self::assertSame('Internal Server Error', $body['title']);
        self::assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
    }

    public function testHidesTheMessageOfADeliberate5xx(): void
    {
        $response = $this->dispatchException(new ServiceUnavailableHttpException(null, 'keycloak at 10.0.0.3 down'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(
            'The service is temporarily unavailable. Please try again.',
            self::body($response)['detail'],
        );
    }

    public function testValidationProblemListsTheFields(): void
    {
        $response = $this->dispatchException(new FieldValidationException([
            ['field' => 'email', 'message' => 'email must be a valid email address'],
            ['field' => 'age', 'message' => 'age must be a non-negative integer'],
        ]));

        self::assertSame(400, $response->getStatusCode());
        $body = self::body($response);
        self::assertSame('2 fields are invalid', $body['detail']);
        self::assertSame(['email', 'age'], array_column($body['errors'], 'field'));
    }

    public function testMethodNotAllowedKeepsTheAllowHeaderAndAPlainDetail(): void
    {
        $response = $this->dispatchException(
            new MethodNotAllowedHttpException(['GET', 'PATCH'], 'No route found for "PUT http://internal/me"'),
            Request::create('/me', 'PUT'),
        );

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, PATCH', $response->headers->get('Allow'));
        self::assertSame('PUT is not allowed here (allowed: GET, PATCH)', self::body($response)['detail']);
    }
}
