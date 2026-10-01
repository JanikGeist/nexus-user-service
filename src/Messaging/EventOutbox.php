<?php

namespace App\Messaging;

use App\Entity\OutboxMessage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Records events for publishing. `record()` only persists: the caller's own
 * `flush()` commits the event together with the change it describes.
 */
final class EventOutbox
{
    public const EVENTS_EXCHANGE = 'nexus.events';
    /** This service's broker user and event namespace. */
    public const SERVICE = 'user';

    private bool $recorded = false;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {}

    /** @param array<string, mixed> $data */
    public function record(string $type, array $data): OutboxMessage
    {
        if (!str_starts_with($type, self::SERVICE.'.') || 3 !== count(explode('.', $type))) {
            // The broker's topic permissions would refuse it.
            throw new \InvalidArgumentException(sprintf('Event type "%s" must be %s.<aggregate>.<event>', $type, self::SERVICE));
        }

        $envelope = Envelope::create($type, $data, $this->clock->now());
        $message = new OutboxMessage(
            $envelope['id'],
            self::EVENTS_EXCHANGE,
            $type,
            json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $this->clock->now(),
        );
        $this->entityManager->persist($message);
        $this->recorded = true;

        return $message;
    }

    /** Whether this request recorded an event, so the relay should run right after it. */
    public function hasRecorded(): bool
    {
        return $this->recorded;
    }
}
