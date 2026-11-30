/**
 * Test doubles for services built on the toolkit (import from "@edb/messaging/testing").
 */
import pino from 'pino';
import type { Queryable } from './db/pg.js';
import { MessageFactory, type Message } from './envelope.js';
import type { Inbox } from './inbox/inbox.js';
import type { OutboxWriter } from './outbox/outbox.js';
import type { Clock, IdGenerator } from './support.js';
import type { TransactionRunner, UnitOfWork } from './consumer/types.js';
import type { DeliveryFailures, OutboundMessage, Producer } from './transport/producer.js';

export const silentLogger = pino({ level: 'silent' });

export class FixedClock implements Clock {
  constructor(private current = new Date('2026-01-01T12:00:00.000Z')) {}
  now(): Date {
    return new Date(this.current);
  }
  advance(ms: number): void {
    this.current = new Date(this.current.getTime() + ms);
  }
}

export class SequentialIds implements IdGenerator {
  private n = 0;
  generate(): string {
    this.n += 1;
    return `00000000-0000-7000-8000-${this.n.toString().padStart(12, '0')}`;
  }
}

export class InMemoryOutbox implements OutboxWriter {
  readonly messages: { topic: string; message: Message<unknown> }[] = [];
  async add(topic: string, message: Message<unknown>): Promise<void> {
    this.messages.push({ topic, message });
  }
  types(): string[] {
    return this.messages.map((m) => m.message.type);
  }
  last(): Message<Record<string, unknown>> {
    const entry = this.messages.at(-1);
    if (!entry) throw new Error('outbox is empty');
    return entry.message as Message<Record<string, unknown>>;
  }
}

/** Placeholder DB handle; in-memory repositories ignore it. */
export const nullDb: Queryable = {
  query: (() => Promise.reject(new Error('nullDb should not be queried'))) as unknown as Queryable['query'],
};

export const unitOfWork = (outbox = new InMemoryOutbox()): UnitOfWork & { outbox: InMemoryOutbox } => ({
  db: nullDb,
  outbox,
});

/** Inbox + transaction runner in one fake: a failing unit of work rolls back its inbox writes. */
export class InMemoryInbox implements Inbox {
  private processed = new Set<string>();
  readonly outbox = new InMemoryOutbox();

  async markAsProcessed(_db: Queryable, messageId: string, consumer: string): Promise<boolean> {
    const key = `${consumer}|${messageId}`;
    if (this.processed.has(key)) return false;
    this.processed.add(key);
    return true;
  }

  readonly transaction: TransactionRunner = async (work) => {
    const snapshot = new Set(this.processed);
    try {
      return await work({ db: nullDb, outbox: this.outbox });
    } catch (error) {
      this.processed = snapshot;
      throw error;
    }
  };
}

export class InMemoryProducer implements Producer {
  readonly sent: OutboundMessage[] = [];
  readonly failures = new Map<string, string>();
  async send(messages: readonly OutboundMessage[]): Promise<DeliveryFailures> {
    const result: DeliveryFailures = new Map();
    for (const m of messages) {
      const failure = this.failures.get(m.id);
      if (failure) result.set(m.id, failure);
      else this.sent.push(m);
    }
    return result;
  }
}

const testFactory = new MessageFactory('test', new SequentialIds(), new FixedClock());

export function testMessage(type: string, aggregateId: string, payload: Record<string, unknown> = {}): Message {
  return { ...testFactory.create(type, aggregateId, payload), id: crypto.randomUUID() };
}
