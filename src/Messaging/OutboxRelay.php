<?php

namespace App\Messaging;

use App\Entity\OutboxMessage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes pending outbox messages, oldest first. The first failure stops the
 * batch so later messages don't overtake it; the next run retries.
 */
final class OutboxRelay
{
    private const BATCH_SIZE = 50;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessagePublisherInterface $publisher,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /** @return int how many messages were published */
    public function relay(): int
    {
        /** @var list<OutboxMessage> $pending */
        $pending = $this->entityManager->getRepository(OutboxMessage::class)->findBy(
            ['sentAt' => null],
            ['createdAt' => 'ASC'],
            self::BATCH_SIZE,
        );

        $sent = 0;
        foreach ($pending as $message) {
            try {
                $this->publisher->publish($message);
            } catch (\Throwable $e) {
                $message->markFailed($e->getMessage());
                $this->entityManager->flush();
                $this->logger->warning('Outbox publish of {type} {id} failed: {error}', [
                    'type' => $message->getRoutingKey(),
                    'id' => $message->getId(),
                    'error' => $e->getMessage(),
                ]);

                return $sent;
            }
            $message->markSent($this->clock->now());
            $this->entityManager->flush();
            ++$sent;
        }

        return $sent;
    }
}
