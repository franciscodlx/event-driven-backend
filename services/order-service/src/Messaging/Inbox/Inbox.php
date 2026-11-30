<?php

declare(strict_types=1);

namespace Messaging\Inbox;

/**
 * Idempotent-consumer store: remembers which messages a consumer already processed.
 *
 * Called inside the handler transaction, so "processed" is recorded atomically with the
 * side effects; a rollback forgets it and the message can be processed again.
 */
interface Inbox
{
    /**
     * @return bool false when the message was already processed by this consumer
     */
    public function markAsProcessed(string $messageId, string $consumer): bool;

    public function pruneProcessedBefore(\DateTimeImmutable $before): int;
}
