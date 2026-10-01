<?php

namespace App\Messaging;

use Symfony\Component\Uid\Uuid;

/**
 * The shared message envelope every service publishes (see nexus-messaging):
 * `{ id, type, version, occurredAt, source, data }`. The `id` doubles as the
 * AMQP message_id, which consumers deduplicate on.
 */
final class Envelope
{
    public const SOURCE = 'nexus-user';

    /**
     * @param array<string, mixed> $data
     * @return array{id: string, type: string, version: int, occurredAt: string, source: string, data: array<string, mixed>}
     */
    public static function create(string $type, array $data, \DateTimeImmutable $occurredAt, int $version = 1): array
    {
        return [
            'id' => Uuid::v4()->toRfc4122(),
            'type' => $type,
            'version' => $version,
            'occurredAt' => $occurredAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'source' => self::SOURCE,
            'data' => $data,
        ];
    }
}
