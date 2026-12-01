<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use Messaging\Consumer\ConsumedMessage;
use Messaging\Consumer\HandlerMap;
use Messaging\Consumer\MessageConsumer;
use Messaging\Consumer\MessageHandler;
use Messaging\Message;
use Messaging\Outbox\OutboxRecord;
use Messaging\Outbox\OutboxRelay;
use Messaging\RetryPolicy;
use Messaging\Tracing\MessageTracing;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\FrozenClock;
use Tests\Support\InMemoryInbox;
use Tests\Support\InMemoryProducer;
use Tests\Support\Messages;
use Tests\Support\RecordingDeadLetterQueue;
use Tests\Support\RecordingSleeper;

/**
 * One trace must survive every asynchronous hop: request → outbox row → relay → Kafka headers → consumer.
 */
final class TracePropagationTest extends TestCase
{
    private InMemoryExporter $exporter;

    private TracerProvider $provider;

    private MessageTracing $tracing;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter;
        $this->provider = new TracerProvider(new SimpleSpanProcessor($this->exporter));
        $this->tracing = new MessageTracing($this->provider, TraceContextPropagator::getInstance());
    }

    #[Test]
    public function the_trace_flows_from_the_writer_through_the_relay_into_the_consumer(): void
    {
        $message = Messages::make('Something', 'order-1');

        // 1. A use case writes to the outbox while a request span is active.
        $request = $this->provider->getTracer('test')->spanBuilder('POST /orders')->startSpan();
        $scope = $request->activate();
        $stored = $this->tracing->captureContext();
        $scope->detach();
        $request->end();
        self::assertArrayHasKey('traceparent', $stored);

        // 2. The relay publishes the row under a PRODUCER span and injects it into the headers.
        $producer = new InMemoryProducer;
        $relay = new OutboxRelay(
            new FakeOutboxStore([new OutboxRecord(1, $message->id, 'test.events', 'order-1', 'Something', $message->toJson(), 0, $stored)]),
            $producer,
            new RetryPolicy(3, 100),
            new FrozenClock,
            new NullLogger,
            tracing: $this->tracing,
        );
        $relay->relayOnce();
        $headers = $producer->sent[0]->headers;

        // 3. The consumer continues the trace; the handler runs with the CONSUMER span active.
        $handler = new ContextCapturingHandler($this->tracing);
        $inbox = new InMemoryInbox;
        (new MessageConsumer(
            'test-consumer',
            (new HandlerMap)->register('Something', $handler),
            $inbox,
            $inbox,
            new RetryPolicy(3, 100),
            new RecordingDeadLetterQueue,
            new RecordingSleeper,
            new NullLogger,
            $this->tracing,
        ))->process(new ConsumedMessage('test.events', 0, 7, 'order-1', $message->toJson(), $headers));

        [$http, $send, $process] = $this->spansByName('POST /orders', 'send test.events', 'process test.events');
        $traceId = $http->getTraceId();

        self::assertSame([$traceId, $traceId], [$send->getTraceId(), $process->getTraceId()]);
        self::assertSame($http->getSpanId(), $send->getParentSpanId());
        self::assertSame($send->getSpanId(), $process->getParentSpanId());
        self::assertSame([SpanKind::KIND_PRODUCER, SpanKind::KIND_CONSUMER], [$send->getKind(), $process->getKind()]);
        self::assertSame('processed', $process->getAttributes()->get('edb.processing.outcome'));
        // Messages the handler writes to the outbox become children of the processing span.
        self::assertStringContainsString($process->getSpanId(), $handler->capturedTraceparent);
    }

    #[Test]
    public function without_an_sdk_tracing_is_a_no_op(): void
    {
        self::assertSame([], MessageTracing::disabled()->captureContext());
    }

    /**
     * @return list<ImmutableSpan>
     */
    private function spansByName(string ...$names): array
    {
        /** @var list<ImmutableSpan> $spans */
        $spans = $this->exporter->getSpans();
        $byName = [];
        foreach ($spans as $span) {
            $byName[$span->getName()] = $span;
        }

        return array_map(static function (string $name) use ($byName): ImmutableSpan {
            self::assertArrayHasKey($name, $byName, "span '$name' was not exported");

            return $byName[$name];
        }, array_values($names));
    }
}

final class ContextCapturingHandler implements MessageHandler
{
    public string $capturedTraceparent = '';

    public function __construct(private readonly MessageTracing $tracing) {}

    public function handle(Message $message): void
    {
        $this->capturedTraceparent = $this->tracing->captureContext()['traceparent'] ?? '';
    }
}
