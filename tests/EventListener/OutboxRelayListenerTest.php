<?php

namespace App\Tests\EventListener;

use App\Entity\OutboxMessage;
use App\EventListener\OutboxRelayListener;
use App\Messaging\AmqpPublisher;
use App\Messaging\EventOutbox;
use App\Messaging\MessagePublisherInterface;
use App\Messaging\OutboxRelay;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class OutboxRelayListenerTest extends TestCase
{
    private int $lookups = 0;

    private function listener(string $amqpUrl, EventOutbox $outbox, ArrayAdapter $cache): OutboxRelayListener
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(function (): array {
            ++$this->lookups;

            return [];
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $relay = new OutboxRelay($em, $this->createStub(MessagePublisherInterface::class), new MockClock(), new NullLogger());

        return new OutboxRelayListener($outbox, $relay, new AmqpPublisher($amqpUrl), $cache, new NullLogger());
    }

    private function outbox(bool $recorded): EventOutbox
    {
        $outbox = new EventOutbox($this->createStub(EntityManagerInterface::class), new MockClock());
        if ($recorded) {
            $outbox->record('user.user.deleted', ['userId' => 'u']);
        }

        return $outbox;
    }

    private function terminate(OutboxRelayListener $listener): void
    {
        $listener(new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response()));
    }

    public function testRelaysRightAfterARequestThatRecordedAnEvent(): void
    {
        $cache = new ArrayAdapter();
        $cache->get('outbox.relay.checked', fn () => true);
        $listener = $this->listener('amqp://user:x@rabbitmq/nexus', $this->outbox(true), $cache);

        $this->terminate($listener);

        self::assertSame(1, $this->lookups);
    }

    public function testOtherwiseRetriesAtMostOncePerInterval(): void
    {
        $listener = $this->listener('amqp://user:x@rabbitmq/nexus', $this->outbox(false), new ArrayAdapter());

        $this->terminate($listener);
        $this->terminate($listener);

        self::assertSame(1, $this->lookups);
    }

    public function testDoesNothingWithoutABroker(): void
    {
        $listener = $this->listener('', $this->outbox(true), new ArrayAdapter());

        $this->terminate($listener);

        self::assertSame(0, $this->lookups);
    }
}
