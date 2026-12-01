import { MessageFactory } from '@edb/messaging';
import { FixedClock, SequentialIds, silentLogger, testMessage, unitOfWork } from '@edb/messaging/testing';
import { beforeEach, describe, expect, it } from 'vitest';
import {
  ProcessPaymentHandler,
  RefundPaymentHandler,
  type PaymentHandlerDeps,
} from '../src/application/payment-handlers.js';
import type { Payment } from '../src/domain/payment.js';
import { GatewayUnavailableError, type PaymentRepository } from '../src/domain/ports.js';
import { SimulatedPaymentGateway } from '../src/infrastructure/simulated-payment-gateway.js';

class InMemoryPayments implements PaymentRepository {
  readonly rows = new Map<string, Payment>();
  async findByOrderId(orderId: string) {
    return this.rows.get(orderId) ?? null;
  }
  async insert(payment: Payment) {
    this.rows.set(payment.orderId, payment);
  }
  async update(payment: Payment) {
    this.rows.set(payment.orderId, payment);
  }
}

const ORDER = '0190c5a4-7b7e-7000-8000-000000000001';
const command = (customerId = 'cust-1', amountCents = 5_000) =>
  testMessage('ProcessPayment', ORDER, { orderId: ORDER, customerId, amount: { cents: amountCents, currency: 'MXN' } });

describe('payment handlers', () => {
  let payments: InMemoryPayments;
  let deps: PaymentHandlerDeps;

  beforeEach(() => {
    payments = new InMemoryPayments();
    const ids = new SequentialIds();
    deps = {
      gateway: new SimulatedPaymentGateway({ approvalLimitCents: 10_000, flakyFailures: 2 }, ids),
      repository: () => payments,
      messages: new MessageFactory('payment-service', ids, new FixedClock()),
      ids,
      clock: new FixedClock(),
      logger: silentLogger,
    };
  });

  it('approves a charge within the limit and announces PaymentCompleted', async () => {
    const uow = unitOfWork();
    const cmd = command();
    await new ProcessPaymentHandler(deps).handle(cmd, uow);

    expect(payments.rows.get(ORDER)?.status).toBe('COMPLETED');
    expect(uow.outbox.last()).toMatchObject({
      type: 'PaymentCompleted',
      aggregateId: ORDER,
      causationId: cmd.id,
      payload: { orderId: ORDER, amountCents: 5_000, currency: 'MXN' },
    });
  });

  it('declines charges above the limit', async () => {
    const uow = unitOfWork();
    await new ProcessPaymentHandler(deps).handle(command('cust-1', 50_000), uow);
    expect(uow.outbox.last()).toMatchObject({ type: 'PaymentFailed', payload: { reason: 'insufficient_funds' } });
  });

  it('never charges twice for the same order, even from a different message', async () => {
    const handler = new ProcessPaymentHandler(deps);
    const uow = unitOfWork();
    await handler.handle(command(), uow);
    await handler.handle(command(), uow);

    expect(payments.rows.size).toBe(1);
    expect(uow.outbox.types()).toEqual(['PaymentCompleted', 'PaymentCompleted']);
  });

  it('surfaces transient gateway errors so the consumer retries', async () => {
    const handler = new ProcessPaymentHandler(deps);
    await expect(handler.handle(command('cust-flaky'), unitOfWork())).rejects.toBeInstanceOf(GatewayUnavailableError);
    await expect(handler.handle(command('cust-flaky'), unitOfWork())).rejects.toBeInstanceOf(GatewayUnavailableError);
    await handler.handle(command('cust-flaky'), unitOfWork());
    expect(payments.rows.get(ORDER)?.status).toBe('COMPLETED');
  });

  it('refunds completed payments exactly once', async () => {
    await new ProcessPaymentHandler(deps).handle(command(), unitOfWork());
    const refund = new RefundPaymentHandler(deps);
    const refundCmd = testMessage('RefundPayment', ORDER, { orderId: ORDER, reason: 'late payment' });

    const first = unitOfWork();
    await refund.handle(refundCmd, first);
    const second = unitOfWork();
    await refund.handle(refundCmd, second);

    expect(payments.rows.get(ORDER)?.status).toBe('REFUNDED');
    expect(first.outbox.types()).toEqual(['PaymentRefunded']);
    expect(second.outbox.types()).toEqual(['PaymentRefunded']);
  });

  it('rejects invalid payloads as non-retryable', async () => {
    await expect(
      new ProcessPaymentHandler(deps).handle(testMessage('ProcessPayment', ORDER, { orderId: 'nope' }), unitOfWork()),
    ).rejects.toThrow(/invalid payload/);
  });
});
