<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use DateTimeImmutable;
use Messaging\Consumer\ConsumedMessage;
use Messaging\Consumer\HandlerMap;
use Messaging\Consumer\MessageConsumer;
use Messaging\Consumer\MessageHandler;
use Messaging\Message;
use Messaging\Metrics\MessagingMetrics;
use Messaging\Outbox\OutboxMonitor;
use Messaging\Outbox\OutboxRecord;
use Messaging\Outbox\OutboxRelay;
use Messaging\Outbox\OutboxStats;
use Messaging\RetryPolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Tests\Support\FrozenClock;
use Tests\Support\InMemoryInbox;
use Tests\Support\InMemoryMetrics;
use Tests\Support\InMemoryProducer;
use Tests\Support\Messages;
use Tests\Support\RecordingDeadLetterQueue;
use Tests\Support\RecordingSleeper;

/**
 * The kit reports the same instruments as `@edb/messaging` (dashboards and alerts depend on the names).
 */
final class MessagingMetricsTest extends TestCase
{
    private InMemoryMetrics $metrics;

    protected function setUp(): void
    {
        $this->metrics = new InMemoryMetrics;
    }

    #[Test]
    public function the_consumer_measures_every_outcome_and_counts_retries(): void
    {
        $consumer = $this->consumer(new FailingTimesHandler(failures: 1));
        $message = Messages::make('Something', 'order-1');

        $consumer->process($this->record($message->toJson(), 'Something'));
        $consumer->process($this->record($message->toJson(), 'Something')); // redelivery
        $consumer->process($this->record('not json', 'Broken'));

        $base = ['messaging.destination.name' => 'test.events', 'messaging.consumer.group.name' => 'test-consumer'];
        self::assertSame(1, $this->metrics->value('messaging.process.duration', $base + ['edb.processing.outcome' => 'processed']));
        self::assertSame(1, $this->metrics->value('messaging.process.duration', $base + ['edb.processing.outcome' => 'duplicate']));
        self::assertSame(1, $this->metrics->value('messaging.process.duration', $base + ['edb.processing.outcome' => 'dead_lettered', 'edb.message.type' => 'Broken']));
        self::assertSame(1, $this->metrics->value('edb.consumer.retries', $base + ['edb.message.type' => 'Something']));
    }

    #[Test]
    public function the_relay_counts_published_and_rescheduled_messages(): void
    {
        $ok = Messages::make('Ok', 'order-1');
        $ko = Messages::make('Ko', 'order-2');
        $producer = new InMemoryProducer;
        $producer->failures[$ko->id] = 'broker unavailable';

        (new OutboxRelay(
            new FakeOutboxStore([
                new OutboxRecord(1, $ok->id, 'test.events', 'order-1', 'Ok', $ok->toJson(), 0),
                new OutboxRecord(2, $ko->id, 'test.events', 'order-2', 'Ko', $ko->toJson(), 0),
            ]),
            $producer,
            new RetryPolicy(3, 100),
            new FrozenClock,
            new NullLogger,
            metrics: new MessagingMetrics($this->metrics->provider),
        ))->relayOnce();

        self::assertSame(1, $this->metrics->value('edb.outbox.relayed', ['edb.relay.outcome' => 'published', 'edb.message.type' => 'Ok']));
        self::assertSame(1, $this->metrics->value('edb.outbox.relayed', ['edb.relay.outcome' => 'retry_scheduled', 'edb.message.type' => 'Ko']));
    }

    #[Test]
    public function outbox_gauges_are_sampled_on_collection(): void
    {
        $monitor = new class implements OutboxMonitor
        {
            public function stats(DateTimeImmutable $now): OutboxStats
            {
                return new OutboxStats(pending: 3, failed: 1, oldestPendingAgeSeconds: 42.5);
            }
        };
        (new MessagingMetrics($this->metrics->provider))->observeOutbox($monitor, new FrozenClock, new NullLogger);

        self::assertSame(3, $this->metrics->value('edb.outbox.pending'));
        self::assertSame(1, $this->metrics->value('edb.outbox.failed'));
        self::assertSame(42.5, $this->metrics->value('edb.outbox.oldest_pending_age'));
    }

    #[Test]
    public function a_failing_sample_is_skipped_instead_of_breaking_the_export(): void
    {
        $monitor = new class implements OutboxMonitor
        {
            public function stats(DateTimeImmutable $now): OutboxStats
            {
                throw new RuntimeException('database down');
            }
        };
        (new MessagingMetrics($this->metrics->provider))->observeOutbox($monitor, new FrozenClock, new NullLogger);

        self::assertNull($this->metrics->value('edb.outbox.pending'));
    }

    private function consumer(MessageHandler $handler): MessageConsumer
    {
        $inbox = new InMemoryInbox;

        return new MessageConsumer(
            'test-consumer',
            (new HandlerMap)->register('Something', $handler),
            $inbox,
            $inbox,
            new RetryPolicy(3, 100),
            new RecordingDeadLetterQueue,
            new RecordingSleeper,
            new NullLogger,
            metrics: new MessagingMetrics($this->metrics->provider),
        );
    }

    private function record(string $body, string $type): ConsumedMessage
    {
        return new ConsumedMessage('test.events', 0, 1, 'order-1', $body, ['message-type' => $type]);
    }
}

final class FailingTimesHandler implements MessageHandler
{
    public function __construct(private int $failures) {}

    public function handle(Message $message): void
    {
        if ($this->failures-- > 0) {
            throw new RuntimeException('transient');
        }
    }
}
