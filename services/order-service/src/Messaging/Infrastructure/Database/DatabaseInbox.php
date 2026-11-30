<?php

declare(strict_types=1);

namespace Messaging\Infrastructure\Database;

use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Messaging\Inbox\Inbox;
use Messaging\Support\Clock;

final readonly class DatabaseInbox implements Inbox
{
    public const string TABLE = 'inbox_messages';

    public function __construct(
        private ConnectionInterface $db,
        private Clock $clock,
    ) {}

    public function markAsProcessed(string $messageId, string $consumer): bool
    {
        // INSERT … ON CONFLICT DO NOTHING: never aborts the surrounding transaction.
        return $this->db->table(self::TABLE)->insertOrIgnore([
            'message_id' => $messageId,
            'consumer' => $consumer,
            'processed_at' => DbTime::format($this->clock->now()),
        ]) === 1;
    }

    public function pruneProcessedBefore(DateTimeImmutable $before): int
    {
        return $this->db->table(self::TABLE)->where('processed_at', '<', DbTime::format($before))->delete();
    }
}
