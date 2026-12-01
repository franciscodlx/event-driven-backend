import type { Span } from '@opentelemetry/api';
import type { Logger } from 'pino';
import type { MessagingMetrics } from '../metrics.js';
import type { RetryPolicy } from '../retry-policy.js';
import { sleep, type Clock, type Sleeper } from '../support.js';
import { markFailed, MessageTracing } from '../tracing.js';
import type { Producer } from '../transport/producer.js';
import type { BatchSession, OutboxRecord, OutboxStore } from './outbox-store.js';

export interface OutboxRelayOptions {
  batchSize?: number;
  pollIntervalMs?: number;
  tracing?: MessageTracing;
  metrics?: MessagingMetrics;
}

/**
 * Forwards committed outbox rows to the broker (at-least-once). A crash between broker ack and
 * "mark published" re-sends the message; consumers deduplicate through their inbox.
 * Each record is sent under a PRODUCER span continuing the trace stored with the row; that span's
 * context travels to the consumer in the Kafka headers.
 */
export class OutboxRelay {
  private running = false;
  private loop: Promise<void> | undefined;
  private readonly batchSize: number;
  private readonly pollIntervalMs: number;
  private readonly tracing: MessageTracing;
  private readonly metrics: MessagingMetrics | undefined;

  constructor(
    private readonly store: OutboxStore,
    private readonly producer: Producer,
    private readonly retryPolicy: RetryPolicy,
    private readonly clock: Clock,
    private readonly logger: Logger,
    options: OutboxRelayOptions = {},
    private readonly sleeper: Sleeper = sleep,
  ) {
    this.batchSize = options.batchSize ?? 100;
    this.pollIntervalMs = options.pollIntervalMs ?? 200;
    this.tracing = options.tracing ?? new MessageTracing();
    this.metrics = options.metrics;
  }

  /** Publishes one batch. Resolves to the number of messages delivered. */
  async relayOnce(): Promise<number> {
    let delivered = 0;
    await this.store.processBatch(this.batchSize, async (records, session) => {
      if (records.length === 0) return;
      const spans = new Map<string, Span>(records.map((r) => [r.id, this.tracing.startSend(r)]));
      const failures = await this.producer.send(
        records.map((r) => ({
          id: r.id,
          topic: r.topic,
          key: r.key,
          value: r.payload,
          headers: {
            'message-id': r.id,
            'message-type': r.type,
            ...this.tracing.headersFor(spans.get(r.id) as Span),
          },
        })),
      );
      const published: string[] = [];
      for (const record of records) {
        const error = failures.get(record.id);
        const span = spans.get(record.id) as Span;
        if (error === undefined) {
          published.push(record.id);
          this.metrics?.recordRelayed(record, 'published');
        } else {
          markFailed(span, error);
          await this.scheduleRetry(session, record, error);
        }
        span.end();
      }
      await session.markPublished(published);
      delivered = published.length;
    });
    return delivered;
  }

  start(): void {
    if (this.running) return;
    this.running = true;
    this.loop = this.run();
    this.logger.info('Outbox relay started');
  }

  async stop(): Promise<void> {
    this.running = false;
    await this.loop;
    this.logger.info('Outbox relay stopped');
  }

  private async run(): Promise<void> {
    while (this.running) {
      try {
        // Drain quickly while there is backlog; back off when idle.
        if ((await this.relayOnce()) === 0) await this.sleeper(this.pollIntervalMs);
      } catch (error) {
        this.logger.error({ err: error }, 'Outbox relay iteration failed');
        await this.sleeper(this.pollIntervalMs * 5);
      }
    }
  }

  private async scheduleRetry(session: BatchSession, record: OutboxRecord, error: string): Promise<void> {
    const attempts = record.attempts + 1;
    const context = { messageId: record.id, messageType: record.type, topic: record.topic, attempts, error };
    if (!this.retryPolicy.canRetry(attempts)) {
      await session.markFailed(record.id, error, attempts, null);
      this.metrics?.recordRelayed(record, 'failed');
      this.logger.fatal(context, 'Outbox message permanently failed; manual intervention required');
      return;
    }
    const delayMs = this.retryPolicy.delayMs(attempts);
    await session.markFailed(record.id, error, attempts, new Date(this.clock.now().getTime() + delayMs));
    this.metrics?.recordRelayed(record, 'retry_scheduled');
    this.logger.warn({ ...context, retryInMs: delayMs }, 'Outbox publish failed; retry scheduled');
  }
}
