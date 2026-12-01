import { MessageFactory, parsePayload, uuidV7Generator } from '@edb/messaging';
import { FixedClock, silentLogger, unitOfWork } from '@edb/messaging/testing';
import { describe, expect, it } from 'vitest';
import { contractViolations, example } from '../../../test-support/contracts.js';
import { ProcessPaymentPayload, RefundPaymentPayload, upcasters } from '../src/application/contract.js';
import { ProcessPaymentHandler, RefundPaymentHandler, type PaymentHandlerDeps } from '../src/application/payment-handlers.js';
import type { Payment } from '../src/domain/payment.js';
import type { PaymentRepository } from '../src/domain/ports.js';
import { SimulatedPaymentGateway } from '../src/infrastructure/simulated-payment-gateway.js';

/** payment-service against contracts/ (ADR-0008): what it consumes and what it produces. */
describe('payment-service contract', () => {
  const rows = new Map<string, Payment>();
  const repository: PaymentRepository = {
    findByOrderId: async (orderId) => rows.get(orderId) ?? null,
    insert: async (p) => void rows.set(p.orderId, p),
    update: async (p) => void rows.set(p.orderId, p),
  };
  const deps: PaymentHandlerDeps = {
    gateway: new SimulatedPaymentGateway({ approvalLimitCents: 1_000_000, flakyFailures: 0 }, uuidV7Generator),
    repository: () => repository,
    messages: new MessageFactory('payment-service', uuidV7Generator, new FixedClock()),
    ids: uuidV7Generator,
    clock: new FixedClock(),
    logger: silentLogger,
  };

  it.each([1, 2])('consumes ProcessPayment v%i (v1 through the upcaster)', (version) => {
    const latest = upcasters.upcast(example('ProcessPayment', version));
    expect(parsePayload(ProcessPaymentPayload, latest).amount).toEqual({ cents: 30_000, currency: 'MXN' });
  });

  it('consumes RefundPayment v1', () => {
    expect(() => parsePayload(RefundPaymentPayload, upcasters.upcast(example('RefundPayment')))).not.toThrow();
  });

  it('produces PaymentCompleted, PaymentFailed and PaymentRefunded as the contract says', async () => {
    const uow = unitOfWork();
    const approved = example('ProcessPayment', 2, '01a22f50-0000-7000-8000-000000000001');
    const declined = example('ProcessPayment', 2, '01a22f50-0000-7000-8000-000000000002');
    const declinedPayload = { ...declined, payload: { ...declined.payload, amount: { cents: 9_999_999, currency: 'MXN' } } };
    await new ProcessPaymentHandler(deps).handle(approved, uow);
    await new ProcessPaymentHandler(deps).handle(declinedPayload, uow);
    await new RefundPaymentHandler(deps).handle(example('RefundPayment', 1, '01a22f50-0000-7000-8000-000000000001'), uow);

    expect(uow.outbox.types()).toEqual(['PaymentCompleted', 'PaymentFailed', 'PaymentRefunded']);
    for (const { message } of uow.outbox.messages) expect(contractViolations(message), message.type).toEqual([]);
  });
});
