<?php

namespace App\Tests\Entity;

use App\Entity\ServiceEntry;
use PHPUnit\Framework\TestCase;

final class ServiceEntryTest extends TestCase
{
    public function testNewEntryHasCreatedAt(): void
    {
        $entry = new ServiceEntry();
        self::assertInstanceOf(\DateTimeImmutable::class, $entry->getCreatedAt());
    }

    public function testSettersAndGetters(): void
    {
        $entry = new ServiceEntry();
        $entry->setSlug('dashboard');
        $entry->setLabel('Dashboard');
        $entry->setMinRole('ROLE_USER');

        self::assertSame('dashboard', $entry->getSlug());
        self::assertSame('Dashboard', $entry->getLabel());
        self::assertSame('ROLE_USER', $entry->getMinRole());
        self::assertNull($entry->getId());
    }
}
