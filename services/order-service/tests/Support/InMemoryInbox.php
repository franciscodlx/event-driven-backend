<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use Messaging\Inbox\Inbox;
use Messaging\Support\TransactionManager;
use Throwable;

/**
 * Inbox + transaction manager in one fake: a failing unit of work rolls back its inbox writes,
 * exactly like the database implementation does.
 */
final class InMemoryInbox implements Inbox, TransactionManager
{
    /** @var array<string, true> */
    private array $processed = [];

    public function markAsProcessed(string $messageId, string $consumer): bool
    {
        $key = $consumer.'|'.$messageId;
        if (isset($this->processed[$key])) {
            return false;
        }
        $this->processed[$key] = true;

        return true;
    }

    public function pruneProcessedBefore(DateTimeImmutable $before): int
    {
        return 0;
    }

    public function run(callable $work): mixed
    {
        $snapshot = $this->processed;
        try {
            return $work();
        } catch (Throwable $e) {
            $this->processed = $snapshot;

            throw $e;
        }
    }
}
