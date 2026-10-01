<?php

namespace App\Tests\Messaging;

use App\Entity\OutboxMessage;
use App\Messaging\AmqpPublisher;
use PHPUnit\Framework\TestCase;

final class AmqpPublisherTest extends TestCase
{
    public function testParsesTheBrokerUrl(): void
    {
        self::assertSame(
            ['host' => 'rabbitmq', 'port' => 5672, 'user' => 'user', 'password' => 'p@ss/word', 'vhost' => 'nexus'],
            AmqpPublisher::parseUrl('amqp://user:p%40ss%2Fword@rabbitmq:5672/nexus'),
        );
        self::assertSame('/', AmqpPublisher::parseUrl('amqp://user:x@rabbitmq')['vhost']);
    }

    public function testRejectsAnUrlThatIsNotAmqp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AmqpPublisher::parseUrl('http://user:x@rabbitmq/nexus');
    }

    public function testStampsTheBrokerUserAndEnvelopeFields(): void
    {
        $message = new OutboxMessage(
            'msg-1',
            'nexus.events',
            'user.user.deleted',
            '{"id":"msg-1","type":"user.user.deleted","occurredAt":"2026-09-30T12:00:00.000Z"}',
            new \DateTimeImmutable(),
        );

        self::assertSame([
            'message_id' => 'msg-1',
            'user_id' => 'user',
            'app_id' => 'nexus-user',
            'type' => 'user.user.deleted',
            'content_type' => 'application/json',
            'delivery_mode' => 2,
            'timestamp' => 1790769600,
        ], AmqpPublisher::properties($message, 'user'));
    }

    public function testIsOnlyConfiguredWithAnUrl(): void
    {
        self::assertFalse((new AmqpPublisher(''))->isConfigured());
        self::assertTrue((new AmqpPublisher('amqp://user:x@rabbitmq/nexus'))->isConfigured());
    }

    public function testRefusesToConnectAsAnotherServicesUser(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('connects as "files"');

        (new AmqpPublisher('amqp://files:x@127.0.0.1:1/nexus'))->publish(
            new OutboxMessage('m', 'nexus.events', 'user.user.deleted', '{}', new \DateTimeImmutable()),
        );
    }
}
