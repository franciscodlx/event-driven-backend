import { beforeEach, describe, expect, it } from 'vitest';
import { HandlerMap } from '../src/consumer/handler-map.js';
import { MessageConsumer } from '../src/consumer/message-consumer.js';
import type { ConsumedMessage, MessageHandler } from '../src/consumer/types.js';
import type { DeadLetterQueue } from '../src/consumer/dead-letter-queue.js';
import { encodeMessage, type Message } from '../src/envelope.js';
import { InvalidPayloadError } from '../src/errors.js';
import { RetryPolicy } from '../src/retry-policy.js';
import { InMemoryInbox, silentLogger, testMessage } from '../src/testing.js';

class FlakyHandler implements MessageHandler {
  calls = 0;
  failTimes = 0;
  fatal = false;
  async handle(message: Message): Promise<void> {
    this.calls += 1;
    if (this.fatal) throw new InvalidPayloadError(`${message.type} is broken`);
    if (this.failTimes-- > 0) throw new Error('transient');
  }
}

const record = (message: Message, offset = '0'): ConsumedMessage => ({
  topic: 't',
  partition: 0,
  offset,
  key: message.aggregateId,
  body: encodeMessage(message),
  headers: { 'message-id': message.id },
});

describe('MessageConsumer', () => {
  let handler: FlakyHandler;
  let parked: { attempts: number }[];
  let sleeps: number[];
  let consumer: MessageConsumer;

  beforeEach(() => {
    handler = new FlakyHandler();
    parked = [];
    sleeps = [];
    const inbox = new InMemoryInbox();
    const dlq: DeadLetterQueue = { park: async (_m, _r, attempts) => void parked.push({ attempts }) };
    consumer = new MessageConsumer({
      consumerName: 'test',
      handlers: new HandlerMap().register('Something', handler),
      inbox,
      transaction: inbox.transaction,
      retryPolicy: new RetryPolicy({ maxAttempts: 3, initialDelayMs: 100, jitter: 0 }),
      deadLetters: dlq,
      logger: silentLogger,
      sleeper: async (ms) => void sleeps.push(ms),
    });
  });

  it('processes once and skips redeliveries', async () => {
    const raw = record(testMessage('Something', 'a'));
    expect(await consumer.process(raw)).toBe('processed');
    expect(await consumer.process(raw)).toBe('duplicate');
    expect(handler.calls).toBe(1);
  });

  it('retries transient failures with backoff (inbox write rolled back each time)', async () => {
    handler.failTimes = 2;
    expect(await consumer.process(record(testMessage('Something', 'a')))).toBe('processed');
    expect(sleeps).toEqual([100, 200]);
  });

  it('dead-letters once retries are exhausted', async () => {
    handler.failTimes = 99;
    expect(await consumer.process(record(testMessage('Something', 'a')))).toBe('dead_lettered');
    expect(parked).toEqual([{ attempts: 3 }]);
  });

  it('does not retry non-retryable errors', async () => {
    handler.fatal = true;
    expect(await consumer.process(record(testMessage('Something', 'a')))).toBe('dead_lettered');
    expect(sleeps).toEqual([]);
  });

  it('dead-letters malformed records and ignores unknown types', async () => {
    expect(
      await consumer.process({ topic: 't', partition: 0, offset: '1', key: null, body: 'garbage', headers: {} }),
    ).toBe('dead_lettered');
    expect(await consumer.process(record(testMessage('Other', 'a')))).toBe('ignored');
    expect(handler.calls).toBe(0);
  });
});
