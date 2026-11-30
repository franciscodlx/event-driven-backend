<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use Messaging\Consumer\ConsumedMessage;
use Messaging\Consumer\HandlerMap;
use Messaging\Consumer\MessageConsumer;
use Messaging\Consumer\MessageHandler;
use Messaging\Consumer\ProcessingOutcome;
use Messaging\Exception\InvalidPayload;
use Messaging\Message;
use Messaging\RetryPolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Tests\Support\InMemoryInbox;
use Tests\Support\Messages;
use Tests\Support\RecordingDeadLetterQueue;
use Tests\Support\RecordingSleeper;

final class MessageConsumerTest extends TestCase
{
    private RecordingDeadLetterQueue $dlq;

    private RecordingSleeper $sleeper;

    private FlakyHandler $handler;

    private MessageConsumer $consumer;

    protected function setUp(): void
    {
        $this->dlq = new RecordingDeadLetterQueue;
        $this->sleeper = new RecordingSleeper;
        $this->handler = new FlakyHandler;
        $inbox = new InMemoryInbox;

        $this->consumer = new MessageConsumer(
            consumerName: 'test-consumer',
            handlers: (new HandlerMap)->register('Something', $this->handler),
            inbox: $inbox,
            transactions: $inbox,
            retryPolicy: new RetryPolicy(maxAttempts: 3, initialDelayMs: 100, jitter: 0.0),
            deadLetters: $this->dlq,
            sleeper: $this->sleeper,
            logger: new NullLogger,
        );
    }

    #[Test]
    public function it_processes_a_message_once_and_skips_redeliveries(): void
    {
        $raw = Messages::consumed(Messages::make('Something', 'a'));

        self::assertSame(ProcessingOutcome::Processed, $this->consumer->process($raw));
        self::assertSame(ProcessingOutcome::Duplicate, $this->consumer->process($raw));
        self::assertSame(1, $this->handler->calls);
    }

    #[Test]
    public function transient_failures_are_retried_with_backoff(): void
    {
        $this->handler->failTimes = 2;

        $outcome = $this->consumer->process(Messages::consumed(Messages::make('Something', 'a')));

        self::assertSame(ProcessingOutcome::Processed, $outcome);
        self::assertSame([100, 200], $this->sleeper->sleeps);
        self::assertSame([], $this->dlq->parked);
    }

    #[Test]
    public function exhausted_retries_end_in_the_dead_letter_queue(): void
    {
        $this->handler->failTimes = 10;

        $outcome = $this->consumer->process(Messages::consumed(Messages::make('Something', 'a')));

        self::assertSame(ProcessingOutcome::DeadLettered, $outcome);
        self::assertCount(1, $this->dlq->parked);
        self::assertSame(3, $this->dlq->parked[0]['attempts']);
    }

    #[Test]
    public function non_retryable_errors_skip_retries(): void
    {
        $this->handler->fatal = true;

        $outcome = $this->consumer->process(Messages::consumed(Messages::make('Something', 'a')));

        self::assertSame(ProcessingOutcome::DeadLettered, $outcome);
        self::assertSame([], $this->sleeper->sleeps);
        self::assertSame(1, $this->dlq->parked[0]['attempts']);
    }

    #[Test]
    public function a_failed_attempt_does_not_mark_the_message_as_processed(): void
    {
        // The inbox write is rolled back together with the failed handler, so the retry
        // is treated as new work instead of being mistaken for a duplicate.
        $this->handler->failTimes = 1;

        self::assertSame(ProcessingOutcome::Processed, $this->consumer->process(Messages::consumed(Messages::make('Something', 'a'))));
    }

    #[Test]
    public function malformed_messages_go_straight_to_the_dlq(): void
    {
        $outcome = $this->consumer->process(new ConsumedMessage('t', 0, 1, null, 'garbage'));

        self::assertSame(ProcessingOutcome::DeadLettered, $outcome);
        self::assertSame(0, $this->handler->calls);
    }

    #[Test]
    public function unknown_types_are_ignored(): void
    {
        self::assertSame(ProcessingOutcome::Ignored, $this->consumer->process(Messages::consumed(Messages::make('Other', 'a'))));
    }
}

final class FlakyHandler implements MessageHandler
{
    public int $calls = 0;

    public int $failTimes = 0;

    public bool $fatal = false;

    public function handle(Message $message): void
    {
        $this->calls++;
        if ($this->fatal) {
            throw InvalidPayload::because($message->type, 'boom');
        }
        if ($this->failTimes-- > 0) {
            throw new RuntimeException('transient');
        }
    }
}
