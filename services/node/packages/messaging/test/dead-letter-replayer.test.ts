import { describe, expect, it } from 'vitest';
import {
  DeadLetterReplayer,
  matches,
  replayHeaders,
  type DeadLetter,
  type DeadLetterReader,
} from '../src/dlq/dead-letter-replayer.js';
import { FixedClock, InMemoryProducer } from '../src/testing.js';

const letter = (offset: string, id: string, key: string, type = 'ProcessPayment', extra = {}): DeadLetter => ({
  topic: 'payment.commands.dlq',
  partition: 0,
  offset,
  key,
  value: `{"id":"${id}"}`,
  headers: {
    'message-id': id,
    'message-type': type,
    traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
    'dlq-original-topic': 'payment.commands',
    'dlq-attempts': '5',
    'dlq-error-message': 'payment provider unavailable',
    'dlq-consumer': 'payment-service',
    ...extra,
  },
});

const reader = (letters: DeadLetter[]): DeadLetterReader & { topics: string[] } => {
  const topics: string[] = [];
  return {
    topics,
    readAll: async (topic) => {
      topics.push(topic);
      return letters;
    },
  };
};

describe('DeadLetterReplayer', () => {
  const letters = [letter('0', 'm-1', 'order-1'), letter('1', 'm-2', 'order-2', 'RefundPayment')];

  it('re-publishes selected letters to the original topic, same key and bytes, without dlq headers', async () => {
    const producer = new InMemoryProducer();
    const source = reader(letters);
    const result = await new DeadLetterReplayer(source, producer, new FixedClock()).replay('payment.commands', {
      keys: ['order-1'],
    });

    expect(source.topics).toEqual(['payment.commands.dlq']);
    expect(result.replayed.map((s) => s.messageId)).toEqual(['m-1']);
    expect(producer.sent).toHaveLength(1);
    const [sent] = producer.sent;
    expect(sent).toMatchObject({ topic: 'payment.commands', key: 'order-1', value: '{"id":"m-1"}' });
    expect(sent?.headers).toEqual({
      'message-id': 'm-1',
      'message-type': 'ProcessPayment',
      traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
      'replay-count': '1',
      'replayed-at': '2026-01-01T12:00:00.000Z',
    });
  });

  it('dry-run reports the selection without publishing', async () => {
    const producer = new InMemoryProducer();
    const result = await new DeadLetterReplayer(reader(letters), producer, new FixedClock()).replay(
      'payment.commands.dlq',
      { all: true },
      { dryRun: true },
    );
    expect(result.replayed).toHaveLength(2);
    expect(producer.sent).toHaveLength(0);
  });

  it('reports letters the broker did not accept', async () => {
    const producer = new InMemoryProducer();
    producer.failures.set('payment.commands.dlq/0/1', 'broker down');
    const result = await new DeadLetterReplayer(reader(letters), producer, new FixedClock()).replay(
      'payment.commands',
      {
        all: true,
      },
    );
    expect(result.replayed.map((s) => s.messageId)).toEqual(['m-1']);
    expect(result.failed).toEqual([expect.objectContaining({ error: 'broker down' })]);
  });

  it('summarises letters for listing', async () => {
    const [summary] = await new DeadLetterReplayer(reader(letters), new InMemoryProducer(), new FixedClock()).list(
      'payment.commands',
    );
    expect(summary).toMatchObject({
      messageId: 'm-1',
      type: 'ProcessPayment',
      originalTopic: 'payment.commands',
      attempts: 5,
      error: 'payment provider unavailable',
      replayCount: 0,
    });
  });
});

describe('selection and headers', () => {
  it('ORs the criteria and matches nothing when empty', () => {
    const l = letter('0', 'm-1', 'order-1');
    expect(matches(l, {})).toBe(false);
    expect(matches(l, { ids: ['m-1'] })).toBe(true);
    expect(matches(l, { types: ['RefundPayment'], keys: ['order-1'] })).toBe(true);
    expect(matches(l, { types: ['RefundPayment'] })).toBe(false);
  });

  it('counts successive replays', () => {
    expect(replayHeaders({ 'replay-count': '2', 'dlq-attempts': '5' }, new Date(0))).toEqual({
      'replay-count': '3',
      'replayed-at': '1970-01-01T00:00:00.000Z',
    });
  });
});
