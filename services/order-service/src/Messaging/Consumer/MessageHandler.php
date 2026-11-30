<?php

declare(strict_types=1);

namespace Messaging\Consumer;

use Messaging\Message;

/**
 * Application-level reaction to one message type.
 *
 * Runs inside a transaction opened by the consumer; throw to roll back and retry,
 * or throw a NonRetryable exception to dead-letter the message immediately.
 */
interface MessageHandler
{
    public function handle(Message $message): void;
}
