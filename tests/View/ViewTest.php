<?php

namespace App\Tests\View;

use App\Entity\ServiceEntry;
use App\Entity\User;
use App\View\ServiceEntryView;
use App\View\UserView;
use PHPUnit\Framework\TestCase;

final class ViewTest extends TestCase
{
    public function testUserIsCamelCaseAndBare(): void
    {
        $user = (new User())->setIdpId('kc')->setEmail('a@b.c')->setUsername('alice')->setFirstName('Alice');

        $view = UserView::of($user);

        self::assertSame(
            ['id', 'idpId', 'email', 'username', 'firstName', 'lastName', 'age', 'avatarUrl', 'roles', 'createdAt', 'updatedAt'],
            array_keys($view),
        );
        self::assertSame('Alice', $view['firstName']);
        self::assertNull($view['avatarUrl']);
    }

    public function testAvatarUrlIsVersionedByUpdatedAt(): void
    {
        $user = (new User())->setIdpId('kc')->setEmail('a@b.c')->setUsername('alice')->setProfilePicture('x.png');
        $user->setUpdatedAt(new \DateTimeImmutable('@1760000000'));
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, \Symfony\Component\Uid\Uuid::fromString('0198f0a0-0000-7000-8000-000000000001'));

        self::assertSame(
            '/users/0198f0a0-0000-7000-8000-000000000001/avatar?v=1760000000',
            UserView::of($user)['avatarUrl'],
        );
    }

    public function testTimestampsAreUtcWithZ(): void
    {
        $at = new \DateTimeImmutable('2026-10-07 17:30:00.123', new \DateTimeZone('Europe/Berlin'));

        self::assertSame('2026-10-07T15:30:00.123Z', UserView::utc($at));
    }

    public function testServiceEntryCardAndFullRecord(): void
    {
        $entry = (new ServiceEntry())->setSlug('grafana')->setLabel('Grafana')->setMinRole('ROLE_ADMIN')
            ->setHealthUrl(null)->setUrl('/grafana');

        self::assertSame(['slug', 'label', 'healthUrl', 'url'], array_keys(ServiceEntryView::card($entry)));
        self::assertSame(
            ['id', 'slug', 'label', 'healthUrl', 'url', 'minRole', 'createdAt'],
            array_keys(ServiceEntryView::full($entry)),
        );
    }
}
