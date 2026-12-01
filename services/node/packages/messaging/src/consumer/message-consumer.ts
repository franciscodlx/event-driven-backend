import type { Span } from '@opentelemetry/api';
import type { Logger } from 'pino';
import { decodeMessage, logContextOf, type Message } from '../envelope.js';
import { errorMessage, MalformedMessageError, NonRetryableError } from '../errors.js';
import type { Inbox } from '../inbox/inbox.js';
import type { RetryPolicy } from '../retry-policy.js';
import { sleep, type Sleeper } from '../support.js';
import type { MessagingMetrics } from '../metrics.js';
import { markFailed, MessageTracing } from '../tracing.js';
import { Upcasters } from '../upcasters.js';
import type { DeadLetterQueue } from './dead-letter-queue.js';
import type { HandlerMap } from './handler-map.js';
import { logContextOfRecord, type ConsumedMessage, type ProcessingOutcome, type TransactionRunner } from './types.js';

export interface MessageConsumerDeps {
  consumerName: string;
  handlers: HandlerMap;
  inbox: Inbox;
  transaction: TransactionRunner;
  retryPolicy: RetryPolicy;
  deadLetters: DeadLetterQueue;
  logger: Logger;
  sleeper?: Sleeper;
  tracing?: MessageTracing;
  metrics?: MessagingMetrics;
  /** Upgrades old payload versions before routing (ADR-0008). Default: every type is at v1. */
  upcasters?: Upcasters;
}

/**
 * Transport-agnostic pipeline:
 *   decode → route → [transaction: inbox dedupe + handler] → retry with backoff → DLQ
 *
 * Retries are blocking on purpose: the partition does not advance until the message is processed
 * or parked, which preserves per-aggregate ordering; the retry policy bounds the stall.
 *
 * Every outcome is measured (`messaging.process.duration`, ADR-0007).
 *
 * Processing runs inside a CONSUMER span continuing the producer's trace; it is active while the
 * handler runs, so messages written to the outbox join the same trace.
 */
export class MessageConsumer {
  private readonly sleeper: Sleeper;
  private readonly tracing: MessageTracing;

  constructor(private readonly deps: MessageConsumerDeps) {
    this.sleeper = deps.sleeper ?? sleep;
    this.tracing = deps.tracing ?? new MessageTracing();
  }

  /** `beforeRetry` lets the transport keep the group session alive (heartbeats) while waiting. */
  process(raw: ConsumedMessage, beforeRetry: () => Promise<void> = async () => undefined): Promise<ProcessingOutcome> {
    const startedAt = performance.now();
    return this.tracing.process(raw, this.deps.consumerName, async (span) => {
      const outcome = await this.processWithin(span, raw, beforeRetry);
      span.setAttribute('edb.processing.outcome', outcome);
      this.deps.metrics?.recordProcessed(raw, this.deps.consumerName, outcome, (performance.now() - startedAt) / 1000);
      return outcome;
    });
  }

  private async processWithin(
    span: Span,
    raw: ConsumedMessage,
    beforeRetry: () => Promise<void>,
  ): Promise<ProcessingOutcome> {
    const { handlers, logger } = this.deps;
    let message: Message;
    try {
      message = decodeMessage(raw.body);
    } catch (error) {
      if (error instanceof MalformedMessageError) return this.deadLetter(span, raw, error, 1, logContextOfRecord(raw));
      throw error;
    }
    span.setAttribute('edb.message.version', message.version);
    try {
      const received = message.version;
      message = (this.deps.upcasters ?? noUpcasters).upcast(message);
      if (message.version !== received) span.setAttribute('edb.message.upcasted_from', received);
    } catch (error) {
      return this.deadLetter(span, raw, error, 1, { ...logContextOf(message), ...logContextOfRecord(raw) });
    }

    const context = { ...logContextOf(message), ...logContextOfRecord(raw) };
    const handler = handlers.find(message.type);
    if (!handler) {
      logger.debug(context, 'No handler for message type; skipping');
      return 'ignored';
    }

    for (let attempt = 1; ; attempt++) {
      try {
        const outcome = await this.deps.transaction(async (uow) => {
          if (!(await this.deps.inbox.markAsProcessed(uow.db, message.id, this.deps.consumerName)))
            return 'duplicate' as const;
          await handler.handle(message, uow);
          return 'processed' as const;
        });
        logger.info(
          { ...context, attempt },
          outcome === 'duplicate' ? 'Duplicate message skipped (already processed)' : 'Message processed',
        );
        return outcome;
      } catch (error) {
        if (error instanceof NonRetryableError || !this.deps.retryPolicy.canRetry(attempt)) {
          return this.deadLetter(span, raw, error, attempt, context);
        }
        const retryInMs = this.deps.retryPolicy.delayMs(attempt);
        this.deps.metrics?.recordRetry(raw, this.deps.consumerName);
        span.addEvent('retry', { attempt, retryInMs, error: errorMessage(error) });
        logger.warn(
          { ...context, attempt, retryInMs, error: errorMessage(error) },
          'Message handling failed; retrying',
        );
        await this.sleeper(retryInMs);
        await beforeRetry();
      }
    }
  }

  private async deadLetter(
    span: Span,
    raw: ConsumedMessage,
    reason: unknown,
    attempts: number,
    context: Record<string, unknown>,
  ): Promise<ProcessingOutcome> {
    markFailed(span, reason, `dead-lettered: ${errorMessage(reason)}`);
    await this.deps.deadLetters.park(raw, reason, attempts);
    this.deps.logger.error({ ...context, attempts, error: errorMessage(reason) }, 'Message sent to dead-letter topic');
    return 'dead_lettered';
  }
}

const noUpcasters = new Upcasters();
