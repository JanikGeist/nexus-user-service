<?php

namespace App\Messaging;

use App\Entity\OutboxMessage;

interface MessagePublisherInterface
{
    /** Publishes one message and returns once the broker has confirmed it; throws otherwise. */
    public function publish(OutboxMessage $message): void;
}
