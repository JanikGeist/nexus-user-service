<?php

namespace App\Tests\Messaging;

use App\Entity\OutboxMessage;
use App\Messaging\EventOutbox;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class EventOutboxTest extends TestCase
{
    public function testRecordPersistsTheEnvelopeWithoutFlushing(): void
    {
        $persisted = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->willReturnCallback(function (object $o) use (&$persisted): void {
            $persisted = $o;
        });
        $em->expects(self::never())->method('flush');
        $outbox = new EventOutbox($em, new MockClock('2026-09-30 12:00:00.123', 'UTC'));

        self::assertFalse($outbox->hasRecorded());
        $message = $outbox->record('user.user.deleted', ['userId' => 'sub-1']);

        self::assertSame($message, $persisted);
        self::assertTrue($outbox->hasRecorded());
        self::assertSame('nexus.events', $message->getExchange());
        self::assertSame('user.user.deleted', $message->getRoutingKey());
        self::assertNull($message->getSentAt());

        $envelope = json_decode($message->getPayload(), true);
        self::assertSame($message->getId(), $envelope['id']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $envelope['id']);
        self::assertSame('user.user.deleted', $envelope['type']);
        self::assertSame(1, $envelope['version']);
        self::assertSame('2026-09-30T12:00:00.123Z', $envelope['occurredAt']);
        self::assertSame('nexus-user', $envelope['source']);
        self::assertSame(['userId' => 'sub-1'], $envelope['data']);
    }

    /** @return iterable<string, array{string}> */
    public static function foreignTypes(): iterable
    {
        yield 'another service' => ['files.file.deleted'];
        yield 'missing aggregate' => ['user.deleted'];
        yield 'too deep' => ['user.user.deleted.now'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignTypes')]
    public function testRecordRefusesTypesOutsideTheUserNamespace(string $type): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');

        $this->expectException(\InvalidArgumentException::class);
        (new EventOutbox($em, new MockClock()))->record($type, []);
    }

    public function testOutboxMessageTracksFailuresAndSending(): void
    {
        $message = new OutboxMessage('id-1', 'nexus.events', 'user.user.deleted', '{}', new \DateTimeImmutable());

        $message->markFailed(str_repeat('x', 1200));
        self::assertSame(1, $message->getAttempts());
        self::assertSame(1000, mb_strlen((string) $message->getLastError()));

        $message->markSent(new \DateTimeImmutable('2026-09-30'));
        self::assertNotNull($message->getSentAt());
        self::assertNull($message->getLastError());
    }
}
