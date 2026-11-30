<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use DateTimeImmutable;
use Messaging\Outbox\OutboxRecord;
use Messaging\Outbox\OutboxRelay;
use Messaging\Outbox\OutboxStore;
use Messaging\RetryPolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\FrozenClock;
use Tests\Support\InMemoryProducer;

final class OutboxRelayTest extends TestCase
{
    #[Test]
    public function delivered_messages_are_marked_published_and_failures_rescheduled(): void
    {
        $store = new FakeOutboxStore([$this->record(1, 'a'), $this->record(2, 'b')]);
        $producer = new InMemoryProducer;
        $producer->failures['b'] = 'broker down';
        $relay = new OutboxRelay($store, $producer, new RetryPolicy(3, 1000, jitter: 0.0), new FrozenClock, new NullLogger);

        self::assertSame(1, $relay->relayOnce());
        self::assertSame(['a'], $store->published);
        self::assertSame(['b', 1, '2026-01-01 12:00:01'], [$store->failed[0][0], $store->failed[0][2], $store->failed[0][3]?->format('Y-m-d H:i:s')]);
    }

    #[Test]
    public function messages_are_dead_after_max_attempts(): void
    {
        $store = new FakeOutboxStore([$this->record(1, 'a', attempts: 2)]);
        $producer = new InMemoryProducer;
        $producer->failures['a'] = 'still down';
        $relay = new OutboxRelay($store, $producer, new RetryPolicy(3, 1000), new FrozenClock, new NullLogger);

        $relay->relayOnce();

        self::assertNull($store->failed[0][3]);
    }

    private function record(int $sequence, string $id, int $attempts = 0): OutboxRecord
    {
        return new OutboxRecord($sequence, $id, 'topic', 'key', 'Type', '{}', $attempts);
    }
}

final class FakeOutboxStore implements OutboxStore
{
    /** @var list<string> */
    public array $published = [];

    /** @var list<array{string, string, int, ?DateTimeImmutable}> */
    public array $failed = [];

    /**
     * @param  list<OutboxRecord>  $records
     */
    public function __construct(private readonly array $records) {}

    public function processBatch(int $limit, callable $work): bool
    {
        $work($this->records);

        return true;
    }

    public function markPublished(array $ids, DateTimeImmutable $at): void
    {
        array_push($this->published, ...$ids);
    }

    public function markFailed(string $id, string $error, int $attempts, ?DateTimeImmutable $retryAt): void
    {
        $this->failed[] = [$id, $error, $attempts, $retryAt];
    }

    public function prunePublished(DateTimeImmutable $before): int
    {
        return 0;
    }
}
