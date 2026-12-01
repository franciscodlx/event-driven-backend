import { context, propagation, SpanKind, trace } from '@opentelemetry/api';
import { AsyncLocalStorageContextManager } from '@opentelemetry/context-async-hooks';
import { W3CTraceContextPropagator } from '@opentelemetry/core';
import { InMemorySpanExporter, SimpleSpanProcessor, TracerProvider } from '@opentelemetry/sdk-trace';
import { afterAll, beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { HandlerMap } from '../src/consumer/handler-map.js';
import { MessageConsumer } from '../src/consumer/message-consumer.js';
import { encodeMessage } from '../src/envelope.js';
import { OutboxRelay } from '../src/outbox/outbox-relay.js';
import type { OutboxRecord, OutboxStore } from '../src/outbox/outbox-store.js';
import { RetryPolicy } from '../src/retry-policy.js';
import { FixedClock, InMemoryInbox, InMemoryProducer, silentLogger, testMessage } from '../src/testing.js';
import { MessageTracing } from '../src/tracing.js';

/** One trace must survive every asynchronous hop: request → outbox row → relay → headers → consumer. */
describe('trace propagation', () => {
  const exporter = new InMemorySpanExporter();
  const provider = new TracerProvider({ spanProcessors: [new SimpleSpanProcessor({ exporter })] });
  const tracing = new MessageTracing(() => provider.getTracer('test'));

  beforeAll(() => {
    context.setGlobalContextManager(new AsyncLocalStorageContextManager().enable());
    propagation.setGlobalPropagator(new W3CTraceContextPropagator());
  });
  afterAll(() => {
    context.disable();
    propagation.disable();
  });
  beforeEach(() => exporter.reset());

  const span = (name: string) => {
    const found = exporter.getFinishedSpans().find((s) => s.name === name);
    if (!found) throw new Error(`span '${name}' was not exported`);
    return found;
  };

  it('flows from the writer through the relay into the consumer', async () => {
    const message = testMessage('Something', 'order-1');

    // 1. A use case writes to the outbox while a request span is active.
    const request = provider.getTracer('test').startSpan('POST /orders');
    const stored = context.with(trace.setSpan(context.active(), request), () => tracing.captureContext());
    request.end();
    expect(stored.traceparent).toBeDefined();

    // 2. The relay publishes the row under a PRODUCER span and injects it into the headers.
    const row: OutboxRecord = {
      sequence: '1',
      id: message.id,
      topic: 'test.events',
      key: 'order-1',
      type: 'Something',
      payload: encodeMessage(message),
      attempts: 0,
      traceContext: stored,
    };
    const store: OutboxStore = {
      processBatch: async (_limit, work) => {
        await work([row], { markPublished: async () => undefined, markFailed: async () => undefined });
        return true;
      },
      prunePublished: async () => 0,
    };
    const producer = new InMemoryProducer();
    await new OutboxRelay(
      store,
      producer,
      new RetryPolicy({ maxAttempts: 3, initialDelayMs: 1 }),
      new FixedClock(),
      silentLogger,
      {
        tracing,
      },
    ).relayOnce();
    const headers = producer.sent[0]?.headers ?? {};

    // 3. The consumer continues the trace; the handler runs with the CONSUMER span active.
    let capturedInHandler: Record<string, string> = {};
    const inbox = new InMemoryInbox();
    const outcome = await new MessageConsumer({
      consumerName: 'test-consumer',
      handlers: new HandlerMap().register('Something', {
        handle: async () => {
          capturedInHandler = tracing.captureContext();
        },
      }),
      inbox,
      transaction: inbox.transaction,
      retryPolicy: new RetryPolicy({ maxAttempts: 3, initialDelayMs: 1 }),
      deadLetters: { park: async () => undefined },
      logger: silentLogger,
      tracing,
    }).process({ topic: 'test.events', partition: 0, offset: '7', key: 'order-1', body: row.payload, headers });

    expect(outcome).toBe('processed');
    const [http, send, process] = [span('POST /orders'), span('send test.events'), span('process test.events')];
    const traceId = http.spanContext().traceId;
    expect([send.spanContext().traceId, process.spanContext().traceId]).toEqual([traceId, traceId]);
    expect(send.parentSpanContext?.spanId).toBe(http.spanContext().spanId);
    expect(process.parentSpanContext?.spanId).toBe(send.spanContext().spanId);
    expect([send.kind, process.kind]).toEqual([SpanKind.PRODUCER, SpanKind.CONSUMER]);
    expect(process.attributes['edb.processing.outcome']).toBe('processed');
    // Messages the handler writes to the outbox become children of the processing span.
    expect(capturedInHandler.traceparent).toContain(process.spanContext().spanId);
  });

  it('marks dead-lettered messages as errors', async () => {
    const inbox = new InMemoryInbox();
    await new MessageConsumer({
      consumerName: 'test-consumer',
      handlers: new HandlerMap(),
      inbox,
      transaction: inbox.transaction,
      retryPolicy: new RetryPolicy({ maxAttempts: 1, initialDelayMs: 1 }),
      deadLetters: { park: async () => undefined },
      logger: silentLogger,
      tracing,
    }).process({ topic: 'test.events', partition: 0, offset: '1', key: null, body: 'not json', headers: {} });

    const processed = span('process test.events');
    expect(processed.status.code).toBe(2); // SpanStatusCode.ERROR
    expect(processed.attributes['edb.processing.outcome']).toBe('dead_lettered');
  });

  it('is a no-op without an SDK', () => {
    expect(new MessageTracing(() => trace.getTracer('noop')).captureContext(context.active())).toEqual({});
  });
});
