import { describe, expect, it } from 'vitest';
import { OutboxRelay } from '../src/outbox/outbox-relay.js';
import type { BatchSession, OutboxRecord, OutboxStore } from '../src/outbox/outbox-store.js';
import { RetryPolicy } from '../src/retry-policy.js';
import { FixedClock, InMemoryProducer, silentLogger } from '../src/testing.js';

const rec = (id: string, attempts = 0): OutboxRecord => ({
  sequence: id,
  id,
  topic: 't',
  key: 'k',
  type: 'T',
  payload: '{}',
  attempts,
});

class FakeStore implements OutboxStore {
  published: string[] = [];
  failed: { id: string; attempts: number; retryAt: Date | null }[] = [];
  constructor(private readonly records: OutboxRecord[]) {}
  async processBatch(_limit: number, work: (r: OutboxRecord[], s: BatchSession) => Promise<void>): Promise<boolean> {
    await work(this.records, {
      markPublished: async (ids) => void this.published.push(...ids),
      markFailed: async (id, _e, attempts, retryAt) => void this.failed.push({ id, attempts, retryAt }),
    });
    return true;
  }
  async prunePublished(): Promise<number> {
    return 0;
  }
}

describe('OutboxRelay', () => {
  it('marks delivered messages published and schedules retries for failures', async () => {
    const store = new FakeStore([rec('a'), rec('b')]);
    const producer = new InMemoryProducer();
    producer.failures.set('b', 'broker down');
    const relay = new OutboxRelay(
      store,
      producer,
      new RetryPolicy({ maxAttempts: 3, initialDelayMs: 1000, jitter: 0 }),
      new FixedClock(),
      silentLogger,
    );

    expect(await relay.relayOnce()).toBe(1);
    expect(store.published).toEqual(['a']);
    expect(store.failed).toEqual([{ id: 'b', attempts: 1, retryAt: new Date('2026-01-01T12:00:01.000Z') }]);
    expect(producer.sent[0]?.headers).toEqual({ 'message-id': 'a', 'message-type': 'T' });
  });

  it('gives up after max attempts', async () => {
    const store = new FakeStore([rec('a', 2)]);
    const producer = new InMemoryProducer();
    producer.failures.set('a', 'still down');
    await new OutboxRelay(
      store,
      producer,
      new RetryPolicy({ maxAttempts: 3, initialDelayMs: 1 }),
      new FixedClock(),
      silentLogger,
    ).relayOnce();
    expect(store.failed[0]?.retryAt).toBeNull();
  });
});
