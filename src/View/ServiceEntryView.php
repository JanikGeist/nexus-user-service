<?php

declare(strict_types=1);

namespace App\View;

use App\Entity\ServiceEntry;

/** JSON shapes of a dashboard service entry: what every user sees, and the admin's full record. */
final class ServiceEntryView
{
    /** @return array<string, mixed> */
    public static function card(ServiceEntry $entry): array
    {
        return [
            'slug' => $entry->getSlug(),
            'label' => $entry->getLabel(),
            'healthUrl' => $entry->getHealthUrl(),
            'url' => $entry->getUrl(),
        ];
    }

    /** @return array<string, mixed> */
    public static function full(ServiceEntry $entry): array
    {
        return [
            'id' => $entry->getId(),
            ...self::card($entry),
            'minRole' => $entry->getMinRole(),
            'createdAt' => UserView::utc($entry->getCreatedAt()),
        ];
    }
}
