<?php

declare(strict_types=1);

namespace Messaging\Outbox;

use Messaging\Message;

/**
 * Write side of the transactional outbox.
 *
 * Must be called inside the same database transaction that changes business state, so the
 * state change and the intent to publish are committed (or rolled back) atomically.
 */
interface Outbox
{
    public function add(string $topic, Message $message): void;
}
