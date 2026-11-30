import type { Queryable } from '../db/pg.js';
import type { Message } from '../envelope.js';
import type { OutboxWriter } from '../outbox/outbox.js';

/** Raw record as received from the broker, before decoding. */
export interface ConsumedMessage {
  readonly topic: string;
  readonly partition: number;
  readonly offset: string;
  readonly key: string | null;
  readonly body: string;
  readonly headers: Readonly<Record<string, string>>;
}

/** Transaction-scoped collaborators handed to every handler. */
export interface UnitOfWork {
  readonly db: Queryable;
  readonly outbox: OutboxWriter;
}

/** Runs `work` atomically and provides it a unit of work bound to that transaction. */
export type TransactionRunner = <T>(work: (uow: UnitOfWork) => Promise<T>) => Promise<T>;

/**
 * Reaction to one message type. Throw to roll back and retry; throw a NonRetryableError to
 * dead-letter the message immediately.
 */
export interface MessageHandler {
  handle(message: Message, uow: UnitOfWork): Promise<void>;
}

export type ProcessingOutcome = 'processed' | 'duplicate' | 'ignored' | 'dead_lettered';

export const logContextOfRecord = (raw: ConsumedMessage) => ({
  topic: raw.topic,
  partition: raw.partition,
  offset: raw.offset,
  key: raw.key,
});
