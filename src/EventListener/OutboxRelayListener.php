<?php

namespace App\EventListener;

use App\Messaging\AmqpPublisher;
use App\Messaging\EventOutbox;
use App\Messaging\OutboxRelay;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Runs the outbox relay after the response has been sent (php-fpm has already
 * finished the request by kernel.terminate, so the client never waits on it).
 *
 * It runs right away when the request recorded an event, and otherwise at most
 * once a minute: nexus-user serves a steady stream of requests (GET /me on every
 * page load), which retries anything a broker outage left behind without a
 * separate worker process.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class OutboxRelayListener
{
    private const RETRY_INTERVAL_SECONDS = 60;

    public function __construct(
        private EventOutbox $outbox,
        private OutboxRelay $relay,
        private AmqpPublisher $publisher,
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(TerminateEvent $event): void
    {
        if (!$this->publisher->isConfigured()) {
            if ($this->outbox->hasRecorded()) {
                $this->logger->error('AMQP_URL is not set: events stay in the outbox until it is');
            }

            return;
        }
        if (!$this->outbox->hasRecorded() && !$this->retryDue()) {
            return;
        }

        try {
            $this->relay->relay();
        } catch (\Throwable $e) {
            $this->logger->error('Outbox relay failed: {error}', ['error' => $e->getMessage()]);
        } finally {
            $this->publisher->close();
        }
    }

    private function retryDue(): bool
    {
        $due = false;
        // The cached value only marks "checked recently"; computing it means we're due.
        $this->cache->get('outbox.relay.checked', function (ItemInterface $item) use (&$due): bool {
            $item->expiresAfter(self::RETRY_INTERVAL_SECONDS);
            $due = true;

            return true;
        });

        return $due;
    }
}
