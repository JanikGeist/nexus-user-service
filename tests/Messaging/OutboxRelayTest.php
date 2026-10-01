<?php

namespace App\Tests\Messaging;

use App\Entity\OutboxMessage;
use App\Messaging\MessagePublisherInterface;
use App\Messaging\OutboxRelay;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class OutboxRelayTest extends TestCase
{
    /** @param list<OutboxMessage> $pending */
    private function relay(array $pending, MessagePublisherInterface $publisher, ?EntityManagerInterface $em = null): OutboxRelay
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($pending);
        $em ??= $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return new OutboxRelay($em, $publisher, new MockClock('2026-09-30 12:00:00'), new NullLogger());
    }

    private function message(string $id): OutboxMessage
    {
        return new OutboxMessage($id, 'nexus.events', 'user.user.deleted', '{}', new \DateTimeImmutable());
    }

    public function testPublishesPendingMessagesInOrderAndMarksThemSent(): void
    {
        $published = [];
        $publisher = $this->createStub(MessagePublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(function (OutboxMessage $m) use (&$published): void {
            $published[] = $m->getId();
        });
        $a = $this->message('a');
        $b = $this->message('b');

        self::assertSame(2, $this->relay([$a, $b], $publisher)->relay());
        self::assertSame(['a', 'b'], $published);
        self::assertNotNull($a->getSentAt());
        self::assertNotNull($b->getSentAt());
    }

    public function testStopsAtTheFirstFailureSoNothingOvertakesIt(): void
    {
        $publisher = $this->createMock(MessagePublisherInterface::class);
        $publisher->expects(self::once())->method('publish')->willThrowException(new \RuntimeException('broker down'));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $a = $this->message('a');
        $b = $this->message('b');

        self::assertSame(0, $this->relay([$a, $b], $publisher, $em)->relay());
        self::assertNull($a->getSentAt());
        self::assertSame(1, $a->getAttempts());
        self::assertSame('broker down', $a->getLastError());
        self::assertSame(0, $b->getAttempts());
    }
}
