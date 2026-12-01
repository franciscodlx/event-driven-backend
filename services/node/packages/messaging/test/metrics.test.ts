import {
  AggregationTemporality,
  DataPointType,
  MeterProvider,
  MetricReader,
  type DataPoint,
  type Histogram,
} from '@opentelemetry/sdk-metrics';
import { beforeEach, describe, expect, it } from 'vitest';
import { HandlerMap } from '../src/consumer/handler-map.js';
import { MessageConsumer } from '../src/consumer/message-consumer.js';
import { encodeMessage } from '../src/envelope.js';
import { MessagingMetrics } from '../src/metrics.js';
import { OutboxRelay } from '../src/outbox/outbox-relay.js';
import type { OutboxMonitor, OutboxRecord, OutboxStore } from '../src/outbox/outbox-store.js';
import { RetryPolicy } from '../src/retry-policy.js';
import { FixedClock, InMemoryInbox, InMemoryProducer, silentLogger, testMessage } from '../src/testing.js';

/** Pull-only reader: collect() on demand, cumulative like the OTLP → Prometheus pipeline. */
class TestReader extends MetricReader {
  constructor() {
    super({ aggregationTemporalitySelector: () => AggregationTemporality.CUMULATIVE });
  }
  protected onForceFlush = async (): Promise<void> => undefined;
  protected onShutdown = async (): Promise<void> => undefined;
}

/** Same instruments as the PHP kit (`MessagingMetricsTest`): dashboards and alerts depend on the names. */
describe('MessagingMetrics', () => {
  let reader: TestReader;
  let metrics: MessagingMetrics;

  beforeEach(() => {
    reader = new TestReader();
    metrics = new MessagingMetrics(new MeterProvider({ readers: [reader] }).getMeter('test'));
  });

  /** Sum/gauge value, or histogram count, of the point of `name` whose attributes include `attributes`. */
  const value = async (name: string, attributes: Record<string, string> = {}): Promise<number | undefined> => {
    const { resourceMetrics } = await reader.collect();
    const metric = resourceMetrics.scopeMetrics.flatMap((s) => s.metrics).find((m) => m.descriptor.name === name);
    const point = (metric?.dataPoints as DataPoint<unknown>[] | undefined)?.find((p) =>
      Object.entries(attributes).every(([k, v]) => p.attributes[k] === v),
    );
    if (!point || !metric) return undefined;
    return metric.dataPointType === DataPointType.HISTOGRAM
      ? (point.value as Histogram).count
      : (point.value as number);
  };

  it('measures every consumer outcome and counts retries', async () => {
    let failures = 1;
    const inbox = new InMemoryInbox();
    const consumer = new MessageConsumer({
      consumerName: 'test-consumer',
      handlers: new HandlerMap().register('Something', {
        handle: async () => {
          if (failures-- > 0) throw new Error('transient');
        },
      }),
      inbox,
      transaction: inbox.transaction,
      retryPolicy: new RetryPolicy({ maxAttempts: 3, initialDelayMs: 1 }),
      deadLetters: { park: async () => undefined },
      logger: silentLogger,
      sleeper: async () => undefined,
      metrics,
    });
    const body = encodeMessage(testMessage('Something', 'order-1'));
    const record = (b: string, type: string) => ({
      topic: 'test.events',
      partition: 0,
      offset: '1',
      key: 'order-1',
      body: b,
      headers: { 'message-type': type },
    });

    await consumer.process(record(body, 'Something'));
    await consumer.process(record(body, 'Something')); // redelivery
    await consumer.process(record('not json', 'Broken'));

    const base = { 'messaging.destination.name': 'test.events', 'messaging.consumer.group.name': 'test-consumer' };
    expect(await value('messaging.process.duration', { ...base, 'edb.processing.outcome': 'processed' })).toBe(1);
    expect(await value('messaging.process.duration', { ...base, 'edb.processing.outcome': 'duplicate' })).toBe(1);
    expect(
      await value('messaging.process.duration', {
        ...base,
        'edb.processing.outcome': 'dead_lettered',
        'edb.message.type': 'Broken',
      }),
    ).toBe(1);
    expect(await value('edb.consumer.retries', { ...base, 'edb.message.type': 'Something' })).toBe(1);
  });

  it('counts relayed messages by outcome', async () => {
    const row = (id: string, type: string): OutboxRecord => ({
      sequence: id,
      id,
      topic: 'test.events',
      key: `order-${id}`,
      type,
      payload: '{}',
      attempts: 0,
    });
    const store: OutboxStore = {
      processBatch: async (_limit, work) => {
        await work([row('1', 'Ok'), row('2', 'Ko')], {
          markPublished: async () => undefined,
          markFailed: async () => undefined,
        });
        return true;
      },
      prunePublished: async () => 0,
    };
    const producer = new InMemoryProducer();
    producer.failures.set('2', 'broker unavailable');

    await new OutboxRelay(
      store,
      producer,
      new RetryPolicy({ maxAttempts: 3, initialDelayMs: 1 }),
      new FixedClock(),
      silentLogger,
      {
        metrics,
      },
    ).relayOnce();

    expect(await value('edb.outbox.relayed', { 'edb.relay.outcome': 'published', 'edb.message.type': 'Ok' })).toBe(1);
    expect(
      await value('edb.outbox.relayed', { 'edb.relay.outcome': 'retry_scheduled', 'edb.message.type': 'Ko' }),
    ).toBe(1);
  });

  it('samples the outbox gauges on collection and skips failing samples', async () => {
    let healthy = true;
    const monitor: OutboxMonitor = {
      stats: async () => {
        if (!healthy) throw new Error('database down');
        return { pending: 3, failed: 1, oldestPendingAgeSeconds: 42.5 };
      },
    };
    metrics.observeOutbox(monitor, silentLogger);

    expect(await value('edb.outbox.pending')).toBe(3);
    expect(await value('edb.outbox.failed')).toBe(1);
    expect(await value('edb.outbox.oldest_pending_age')).toBe(42.5);

    // A failing sample is logged and skipped; the rest of the export still succeeds.
    healthy = false;
    expect((await reader.collect()).errors).toEqual([]);
  });
});
