<?php

namespace App\Messaging;

use App\Entity\OutboxMessage;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * Publishes to RabbitMQ with publisher confirms. The connection is opened on
 * first use and kept for the rest of the process; `close()` ends it.
 *
 * `user_id` is stamped with the broker user from AMQP_URL. RabbitMQ rejects a
 * user_id that differs from the connection's user, which is what lets consumers
 * trust it as the caller.
 */
final class AmqpPublisher implements MessagePublisherInterface
{
    private const CONFIRM_TIMEOUT_SECONDS = 5.0;
    private const IO_TIMEOUT_SECONDS = 3.0;

    private ?AMQPStreamConnection $connection = null;
    private ?AMQPChannel $channel = null;

    public function __construct(private string $amqpUrl) {}

    public function isConfigured(): bool
    {
        return '' !== trim($this->amqpUrl);
    }

    public function publish(OutboxMessage $message): void
    {
        $channel = $this->channel();
        $nacked = false;
        $channel->set_nack_handler(static function () use (&$nacked): void { $nacked = true; });

        $channel->basic_publish(
            new AMQPMessage($message->getPayload(), self::properties($message, self::parseUrl($this->amqpUrl)['user'])),
            $message->getExchange(),
            $message->getRoutingKey(),
        );
        $channel->wait_for_pending_acks(self::CONFIRM_TIMEOUT_SECONDS);

        if ($nacked) {
            throw new \RuntimeException(sprintf('Broker refused message %s', $message->getId()));
        }
    }

    public function close(): void
    {
        try {
            $this->channel?->close();
            $this->connection?->close();
        } catch (\Throwable) {
            // Closing a connection that already failed is not an error.
        }
        $this->channel = null;
        $this->connection = null;
    }

    /** @return array<string, mixed> */
    public static function properties(OutboxMessage $message, string $brokerUser): array
    {
        /** @var array{type?: string, occurredAt?: string} $envelope */
        $envelope = json_decode($message->getPayload(), true, flags: JSON_THROW_ON_ERROR);
        $occurredAt = isset($envelope['occurredAt']) ? strtotime($envelope['occurredAt']) : false;

        return [
            'message_id' => $message->getId(),
            'user_id' => $brokerUser,
            'app_id' => Envelope::SOURCE,
            'type' => $envelope['type'] ?? $message->getRoutingKey(),
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'timestamp' => false !== $occurredAt ? $occurredAt : time(),
        ];
    }

    /** @return array{host: string, port: int, user: string, password: string, vhost: string} */
    public static function parseUrl(string $url): array
    {
        $parts = parse_url($url);
        if (false === $parts || !in_array($parts['scheme'] ?? '', ['amqp', 'amqps'], true) || !isset($parts['host'], $parts['user'])) {
            throw new \InvalidArgumentException('AMQP_URL must look like amqp://<user>:<password>@<host>:<port>/<vhost>');
        }

        return [
            'host' => $parts['host'],
            'port' => $parts['port'] ?? 5672,
            'user' => rawurldecode($parts['user']),
            'password' => rawurldecode($parts['pass'] ?? ''),
            'vhost' => rawurldecode(ltrim($parts['path'] ?? '/', '/')) ?: '/',
        ];
    }

    private function channel(): AMQPChannel
    {
        if (null !== $this->channel && $this->channel->is_open()) {
            return $this->channel;
        }
        $url = self::parseUrl($this->amqpUrl);
        if (EventOutbox::SERVICE !== $url['user']) {
            throw new \InvalidArgumentException(sprintf('AMQP_URL connects as "%s", but this service publishes as "%s"', $url['user'], EventOutbox::SERVICE));
        }
        $this->connection = new AMQPStreamConnection(
            $url['host'], $url['port'], $url['user'], $url['password'], $url['vhost'],
            connection_timeout: self::IO_TIMEOUT_SECONDS,
            read_write_timeout: self::IO_TIMEOUT_SECONDS,
        );
        $this->channel = $this->connection->channel();
        $this->channel->confirm_select();

        return $this->channel;
    }
}
