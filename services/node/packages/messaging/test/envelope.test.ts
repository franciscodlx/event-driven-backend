import { describe, expect, it } from 'vitest';
import { z } from 'zod';
import { decodeMessage, encodeMessage, MessageFactory, parsePayload } from '../src/envelope.js';
import { InvalidPayloadError, MalformedMessageError } from '../src/errors.js';
import { FixedClock, SequentialIds, testMessage } from '../src/testing.js';

describe('envelope', () => {
  it('round-trips through JSON', () => {
    const message = testMessage('StockReserved', 'order-1', { orderId: 'order-1' });
    expect(decodeMessage(encodeMessage(message))).toEqual(message);
  });

  it('decodes envelopes produced by the PHP service', () => {
    const php =
      '{"id":"0190c5a4-7b7e-7000-8000-000000000001","type":"ReserveStock","version":1,"source":"order-service",' +
      '"occurredAt":"2026-01-01T12:00:00.000Z","aggregateId":"o-1","correlationId":"o-1","causationId":null,"payload":{"orderId":"o-1"}}';
    expect(decodeMessage(php).source).toBe('order-service');
  });

  it.each([['{oops'], ['"text"'], ['{"id":"x","type":"T"}']])('rejects malformed input %s', (raw) => {
    expect(() => decodeMessage(raw)).toThrow(MalformedMessageError);
  });

  it('inherits correlation and sets causation from the triggering message', () => {
    const factory = new MessageFactory('svc', new SequentialIds(), new FixedClock());
    const cause = testMessage('Cmd', 'agg');
    const reply = factory.create('Evt', 'agg', {}, cause);
    expect(reply).toMatchObject({ correlationId: cause.correlationId, causationId: cause.id, source: 'svc' });
  });

  it('turns payload contract violations into non-retryable errors', () => {
    expect(() => parsePayload(z.object({ orderId: z.string().uuid() }), testMessage('X', 'a', { orderId: 1 }))).toThrow(
      InvalidPayloadError,
    );
  });
});
