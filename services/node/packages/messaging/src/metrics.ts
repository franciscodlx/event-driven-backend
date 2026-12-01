import { metrics, type Attributes, type Counter, type Histogram, type Meter } from '@opentelemetry/api';
import type { Logger } from 'pino';
import type { ConsumedMessage, ProcessingOutcome } from './consumer/types.js';
import { errorMessage } from './errors.js';
import type { OutboxMonitor, OutboxRecord } from './outbox/outbox-store.js';

export type RelayOutcome = 'published' | 'retry_scheduled' | 'failed';

/** Message handling is milliseconds when healthy and tens of seconds while retrying. */
const DURATION_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30, 60];

/**
 * Metrics of the messaging kit — same names and attributes as the PHP `Messaging\Metrics\MessagingMetrics`
 * (dashboards and alerts depend on them, ADR-0007):
 *
 * | instrument                        | type      | attributes                                              |
 * |-----------------------------------|-----------|---------------------------------------------------------|
 * | messaging.process.duration (s)    | histogram | destination, consumer group, message type, outcome      |
 * | edb.consumer.retries              | counter   | destination, consumer group, message type               |
 * | edb.outbox.relayed                | counter   | destination, message type, edb.relay.outcome            |
 * | edb.outbox.pending / .failed      | gauge     | —                                                       |
 * | edb.outbox.oldest_pending_age (s) | gauge     | —                                                       |
 *
 * Only `@opentelemetry/api` is used. Unlike tracers there is no proxy meter provider, so the SDK
 * (`@edb/telemetry/register`) must be registered before this class is instantiated.
 */
export class MessagingMetrics {
  private readonly meter: Meter;
  private readonly processDuration: Histogram;
  private readonly retries: Counter;
  private readonly relayed: Counter;

  constructor(meter: Meter = metrics.getMeter('edb.messaging')) {
    this.meter = meter;
    this.processDuration = meter.createHistogram('messaging.process.duration', {
      unit: 's',
      description: 'Time to process a consumed message, retries included',
      advice: { explicitBucketBoundaries: DURATION_BUCKETS },
    });
    this.retries = meter.createCounter('edb.consumer.retries', {
      unit: '{retry}',
      description: 'In-place retries of a failing message handler',
    });
    this.relayed = meter.createCounter('edb.outbox.relayed', {
      unit: '{message}',
      description: 'Outbox messages handed to the broker, by outcome',
    });
  }

  recordProcessed(raw: ConsumedMessage, consumerGroup: string, outcome: ProcessingOutcome, seconds: number): void {
    this.processDuration.record(seconds, {
      ...consumerAttributes(raw, consumerGroup),
      'edb.processing.outcome': outcome,
    });
  }

  recordRetry(raw: ConsumedMessage, consumerGroup: string): void {
    this.retries.add(1, consumerAttributes(raw, consumerGroup));
  }

  recordRelayed(record: OutboxRecord, outcome: RelayOutcome): void {
    this.relayed.add(1, {
      'messaging.destination.name': record.topic,
      'edb.message.type': record.type,
      'edb.relay.outcome': outcome,
    });
  }

  /**
   * Outbox backlog gauges, sampled on every metrics export. Only one process per database should
   * register them (the one running the relay).
   */
  observeOutbox(monitor: OutboxMonitor, logger: Logger): void {
    const pending = this.meter.createObservableGauge('edb.outbox.pending', {
      unit: '{message}',
      description: 'Outbox messages waiting to be published',
    });
    const failed = this.meter.createObservableGauge('edb.outbox.failed', {
      unit: '{message}',
      description: 'Outbox messages that exhausted their retries',
    });
    const age = this.meter.createObservableGauge('edb.outbox.oldest_pending_age', {
      unit: 's',
      description: 'Age of the oldest unpublished outbox message',
    });
    this.meter.addBatchObservableCallback(
      async (result) => {
        try {
          const stats = await monitor.stats();
          result.observe(pending, stats.pending);
          result.observe(failed, stats.failed);
          result.observe(age, stats.oldestPendingAgeSeconds);
        } catch (error) {
          // A missing sample beats a broken export; absent series raise their own alert.
          logger.warn({ error: errorMessage(error) }, 'Could not sample outbox stats');
        }
      },
      [pending, failed, age],
    );
  }
}

const consumerAttributes = (raw: ConsumedMessage, consumerGroup: string): Attributes => ({
  'messaging.destination.name': raw.topic,
  'messaging.consumer.group.name': consumerGroup,
  'edb.message.type': raw.headers['message-type'] ?? 'unknown',
});
