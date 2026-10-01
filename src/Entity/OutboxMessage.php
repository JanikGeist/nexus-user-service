<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A message waiting to be published to RabbitMQ. It is persisted in the same
 * flush (one transaction) as the change it reports, and OutboxRelay publishes
 * it afterwards, so a broker outage delays the event instead of losing it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'outbox_message')]
#[ORM\Index(name: 'idx_outbox_pending', columns: ['sent_at', 'created_at'])]
class OutboxMessage
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $id;

    #[ORM\Column(length: 64)]
    private string $exchange;

    #[ORM\Column(name: 'routing_key', length: 255)]
    private string $routingKey;

    /** The JSON envelope, exactly as it is published. */
    #[ORM\Column(type: 'text')]
    private string $payload;

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column(name: 'last_error', length: 1000, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'sent_at', nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    public function __construct(string $id, string $exchange, string $routingKey, string $payload, \DateTimeImmutable $createdAt)
    {
        $this->id = $id;
        $this->exchange = $exchange;
        $this->routingKey = $routingKey;
        $this->payload = $payload;
        $this->createdAt = $createdAt;
    }

    public function getId(): string { return $this->id; }
    public function getExchange(): string { return $this->exchange; }
    public function getRoutingKey(): string { return $this->routingKey; }
    public function getPayload(): string { return $this->payload; }
    public function getAttempts(): int { return $this->attempts; }
    public function getLastError(): ?string { return $this->lastError; }
    public function getSentAt(): ?\DateTimeImmutable { return $this->sentAt; }

    public function markSent(\DateTimeImmutable $at): void
    {
        $this->sentAt = $at;
        $this->lastError = null;
    }

    public function markFailed(string $error): void
    {
        ++$this->attempts;
        $this->lastError = mb_substr($error, 0, 1000);
    }
}
