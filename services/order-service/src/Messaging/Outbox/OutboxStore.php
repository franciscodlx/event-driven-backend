<?php

declare(strict_types=1);

namespace Messaging\Outbox;

use DateTimeImmutable;

/**
 * Read/maintenance side of the outbox, used only by the relay.
 */
interface OutboxStore
{
    /**
     * Opens a transaction, takes the relay lock (single active relay, hot standbys) and hands
     * $work the next publishable records in commit order. Messages whose key has an earlier
     * message waiting for a retry are held back to preserve per-key ordering.
     *
     * @param  callable(list<OutboxRecord>): void  $work
     * @return bool false when another relay instance currently holds the lock
     */
    public function processBatch(int $limit, callable $work): bool;

    /**
     * @param  list<string>  $ids
     */
    public function markPublished(array $ids, DateTimeImmutable $at): void;

    /**
     * @param  DateTimeImmutable|null  $retryAt  null marks the message as permanently failed
     */
    public function markFailed(string $id, string $error, int $attempts, ?DateTimeImmutable $retryAt): void;

    /**
     * Deletes published messages older than $before. Returns the number of deleted rows.
     */
    public function prunePublished(DateTimeImmutable $before): int;
}
