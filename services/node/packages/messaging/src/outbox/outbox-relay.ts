import type { Logger } from 'pino';
import type { RetryPolicy } from '../retry-policy.js';
import { sleep, type Clock, type Sleeper } from '../support.js';
import type { Producer } from '../transport/producer.js';
import type { BatchSession, OutboxRecord, OutboxStore } from './outbox-store.js';

export interface OutboxRelayOptions {
  batchSize?: number;
  pollIntervalMs?: number;
}

/**
 * Forwards committed outbox rows to the broker (at-least-once). A crash between broker ack and
 * "mark published" re-sends the message; consumers deduplicate through their inbox.
 */
export class OutboxRelay {
  private running = false;
  private loop: Promise<void> | undefined;
  private readonly batchSize: number;
  private readonly pollIntervalMs: number;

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
  }

  /** Publishes one batch. Resolves to the number of messages delivered. */
  async relayOnce(): Promise<number> {
    let delivered = 0;
    await this.store.processBatch(this.batchSize, async (records, session) => {
      if (records.length === 0) return;
      const failures = await this.producer.send(
        records.map((r) => ({
          id: r.id,
          topic: r.topic,
          key: r.key,
          value: r.payload,
          headers: { 'message-id': r.id, 'message-type': r.type },
        })),
      );
      const published: string[] = [];
      for (const record of records) {
        const error = failures.get(record.id);
        if (error === undefined) published.push(record.id);
        else await this.scheduleRetry(session, record, error);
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
      this.logger.fatal(context, 'Outbox message permanently failed; manual intervention required');
      return;
    }
    const delayMs = this.retryPolicy.delayMs(attempts);
    await session.markFailed(record.id, error, attempts, new Date(this.clock.now().getTime() + delayMs));
    this.logger.warn({ ...context, retryInMs: delayMs }, 'Outbox publish failed; retry scheduled');
  }
}
