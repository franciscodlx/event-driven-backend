<?php

declare(strict_types=1);

namespace Messaging\Tracing;

use Messaging\Consumer\ConsumedMessage;
use Messaging\Outbox\OutboxRecord;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\Propagation\NoopTextMapPropagator;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface as SdkTracerProvider;

/**
 * Carries W3C trace context across the asynchronous hops of the messaging kit:
 *
 *   active span ──captureContext()──▶ outbox row ──startSend()──▶ Kafka headers ──startProcess()──▶ handler
 *
 * The outbox hop is the reason this exists: the relay publishes long after (and in another process
 * than) the transaction that wrote the message, so the context must be persisted with the row.
 * Only the OpenTelemetry API is used; without a configured SDK every call is a cheap no-op.
 */
final readonly class MessageTracing
{
    private const string INSTRUMENTATION = 'edb.messaging';

    private TracerInterface $tracer;

    public function __construct(
        private TracerProviderInterface $provider,
        private TextMapPropagatorInterface $propagator,
    ) {
        $this->tracer = $provider->getTracer(self::INSTRUMENTATION);
    }

    public static function fromGlobals(): self
    {
        return new self(Globals::tracerProvider(), Globals::propagator());
    }

    public static function disabled(): self
    {
        return new self(new NoopTracerProvider, NoopTextMapPropagator::getInstance());
    }

    /**
     * Serialises the active trace context (`traceparent`/`tracestate`) so it can be stored with an
     * outbox row. Empty when there is no active, sampled-or-not span.
     *
     * @return array<string, string>
     */
    public function captureContext(): array
    {
        $carrier = [];
        $this->propagator->inject($carrier);

        return $carrier;
    }

    /**
     * PRODUCER span for one outbox record, child of the context captured when it was written.
     */
    public function startSend(OutboxRecord $record): SpanInterface
    {
        return $this->tracer->spanBuilder('send '.$record->topic)
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->setParent($this->propagator->extract($record->traceContext))
            ->setAttributes([
                'messaging.system' => 'kafka',
                'messaging.operation.type' => 'send',
                'messaging.destination.name' => $record->topic,
                'messaging.message.id' => $record->id,
                'messaging.kafka.message.key' => $record->key,
                'edb.message.type' => $record->type,
                'edb.outbox.attempt' => $record->attempts + 1,
            ])
            ->startSpan();
    }

    /**
     * CONSUMER span for a received record, continuing the trace carried in its headers.
     */
    public function startProcess(ConsumedMessage $message, string $consumerGroup): SpanInterface
    {
        return $this->tracer->spanBuilder('process '.$message->topic)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setParent($this->propagator->extract($message->headers))
            ->setAttributes([
                'messaging.system' => 'kafka',
                'messaging.operation.type' => 'process',
                'messaging.destination.name' => $message->topic,
                'messaging.destination.partition.id' => (string) $message->partition,
                'messaging.kafka.offset' => $message->offset,
                'messaging.consumer.group.name' => $consumerGroup,
                'messaging.message.id' => $message->headers['message-id'] ?? null,
                'messaging.kafka.message.key' => $message->key,
                'edb.message.type' => $message->headers['message-type'] ?? null,
            ])
            ->startSpan();
    }

    /**
     * Headers that make `$span` the parent of whatever consumes the record.
     *
     * @return array<string, string>
     */
    public function headersFor(SpanInterface $span): array
    {
        $carrier = [];
        $this->propagator->inject($carrier, null, $span->storeInContext(Context::getCurrent()));

        return $carrier;
    }

    /**
     * Exports buffered spans. Long-running workers call it when idle so traces show up promptly
     * without giving up batching while busy.
     */
    public function flush(): void
    {
        if ($this->provider instanceof SdkTracerProvider) {
            $this->provider->forceFlush();
        }
    }
}
