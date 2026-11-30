<?php

declare(strict_types=1);

namespace Messaging\Infrastructure\Database;

use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Messaging\Message;
use Messaging\Outbox\Outbox;
use Messaging\Outbox\OutboxRecord;
use Messaging\Outbox\OutboxStore;
use Messaging\Support\Clock;

final readonly class DatabaseOutbox implements Outbox, OutboxStore
{
    public const string TABLE = 'outbox_messages';

    /** Arbitrary, stable advisory-lock id: only one relay per database publishes at a time. */
    private const int RELAY_LOCK_ID = 7_270_001;

    private const string PENDING = 'pending';

    private const string PUBLISHED = 'published';

    private const string FAILED = 'failed';

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {}

    public function add(string $topic, Message $message): void
    {
        $now = DbTime::format($this->clock->now());

        $this->db->table(self::TABLE)->insert([
            'id' => $message->id,
            'topic' => $topic,
            'message_key' => $message->aggregateId,
            'type' => $message->type,
            'payload' => $message->toJson(),
            'status' => self::PENDING,
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
        ]);
    }

    public function processBatch(int $limit, callable $work): bool
    {
        return $this->db->transaction(function () use ($limit, $work): bool {
            if (! $this->acquireRelayLock()) {
                return false;
            }
            $work($this->nextBatch($limit));

            return true;
        });
    }

    public function markPublished(array $ids, DateTimeImmutable $at): void
    {
        if ($ids === []) {
            return;
        }

        $this->db->table(self::TABLE)->whereIn('id', $ids)->update([
            'status' => self::PUBLISHED,
            'published_at' => DbTime::format($at),
            'last_error' => null,
        ]);
    }

    public function markFailed(string $id, string $error, int $attempts, ?DateTimeImmutable $retryAt): void
    {
        $this->db->table(self::TABLE)->where('id', $id)->update([
            'status' => $retryAt === null ? self::FAILED : self::PENDING,
            'attempts' => $attempts,
            'last_error' => mb_substr($error, 0, 2000),
            'available_at' => $retryAt === null ? DbTime::format($this->clock->now()) : DbTime::format($retryAt),
        ]);
    }

    public function prunePublished(DateTimeImmutable $before): int
    {
        return $this->db->table(self::TABLE)
            ->where('status', self::PUBLISHED)
            ->where('published_at', '<', DbTime::format($before))
            ->delete();
    }

    /**
     * @return list<OutboxRecord>
     */
    private function nextBatch(int $limit): array
    {
        $now = DbTime::format($this->clock->now());

        return array_values($this->db->table(self::TABLE.' as o')
            ->select(['o.sequence', 'o.id', 'o.topic', 'o.message_key', 'o.type', 'o.payload', 'o.attempts'])
            ->where('o.status', self::PENDING)
            ->where('o.available_at', '<=', $now)
            // Do not overtake an earlier message of the same key that is waiting for a retry.
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')
                ->from(self::TABLE.' as b')
                ->whereColumn('b.message_key', 'o.message_key')
                ->whereColumn('b.sequence', '<', 'o.sequence')
                ->where('b.status', self::PENDING)
                ->where('b.available_at', '>', $now))
            ->orderBy('o.sequence')
            ->limit($limit)
            ->get()
            ->map(static fn (object $row) => new OutboxRecord(
                sequence: (int) $row->sequence,
                id: (string) $row->id,
                topic: (string) $row->topic,
                key: (string) $row->message_key,
                type: (string) $row->type,
                payload: (string) $row->payload,
                attempts: (int) $row->attempts,
            ))
            ->all());
    }

    private function acquireRelayLock(): bool
    {
        if ($this->db->getDriverName() !== 'pgsql') {
            return true; // single-process engines (sqlite in tests) need no leader election
        }

        $row = $this->db->selectOne('SELECT pg_try_advisory_xact_lock(?) AS locked', [self::RELAY_LOCK_ID]);

        return (bool) $row->locked;
    }
}
