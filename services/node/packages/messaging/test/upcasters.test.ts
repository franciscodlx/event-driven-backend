import { describe, expect, it } from 'vitest';
import { testMessage } from '../src/testing.js';
import { UnsupportedMessageVersionError, Upcasters } from '../src/upcasters.js';

describe('Upcasters', () => {
  const upcasters = new Upcasters().register('ProcessPayment', 1, ({ amountCents, currency, ...rest }) => ({
    ...rest,
    amount: { cents: amountCents, currency },
  }));

  it('upgrades old payloads to the latest version', () => {
    const v1 = {
      ...testMessage('ProcessPayment', 'o-1', { orderId: 'o-1', amountCents: 300, currency: 'MXN' }),
      version: 1,
    };
    const latest = upcasters.upcast(v1);
    expect(latest.version).toBe(2);
    expect(latest.payload).toEqual({ orderId: 'o-1', amount: { cents: 300, currency: 'MXN' } });
  });

  it('leaves current messages and types without history untouched', () => {
    const v2 = { ...testMessage('ProcessPayment', 'o-1', { amount: {} }), version: 2 };
    expect(upcasters.upcast(v2)).toBe(v2);
    expect(upcasters.latest('RefundPayment')).toBe(1);
  });

  it('rejects versions newer than the consumer understands (non-retryable → DLQ)', () => {
    const v9 = { ...testMessage('ProcessPayment', 'o-1'), version: 9 };
    expect(() => upcasters.upcast(v9)).toThrow(UnsupportedMessageVersionError);
  });
});

describe('MessageConsumer with upcasters', () => {
  it('hands the handler the latest version and parks unknown future versions', async () => {
    const { MessageConsumer } = await import('../src/consumer/message-consumer.js');
    const { HandlerMap } = await import('../src/consumer/handler-map.js');
    const { RetryPolicy } = await import('../src/retry-policy.js');
    const { encodeMessage } = await import('../src/envelope.js');
    const { InMemoryInbox, silentLogger } = await import('../src/testing.js');
    const seen: unknown[] = [];
    const parked: unknown[] = [];
    const inbox = new InMemoryInbox();
    const consumer = new MessageConsumer({
      consumerName: 'payments',
      handlers: new HandlerMap().register('ProcessPayment', { handle: async (m) => void seen.push(m.payload) }),
      inbox,
      transaction: inbox.transaction,
      retryPolicy: new RetryPolicy({ maxAttempts: 3, initialDelayMs: 1 }),
      deadLetters: { park: async (_raw, reason) => void parked.push(reason) },
      logger: silentLogger,
      upcasters: new Upcasters().register('ProcessPayment', 1, ({ amountCents, currency, ...rest }) => ({
        ...rest,
        amount: { cents: amountCents, currency },
      })),
    });
    const record = (version: number) => ({
      topic: 'payment.commands',
      partition: 0,
      offset: '1',
      key: 'o-1',
      headers: {},
      body: encodeMessage({ ...testMessage('ProcessPayment', 'o-1', { amountCents: 5, currency: 'MXN' }), version }),
    });

    expect(await consumer.process(record(1))).toBe('processed');
    expect(seen).toEqual([{ amount: { cents: 5, currency: 'MXN' } }]);
    expect(await consumer.process(record(7))).toBe('dead_lettered');
    expect(parked[0]).toBeInstanceOf(UnsupportedMessageVersionError);
  });
});
