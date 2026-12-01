import { describe, expect, it } from 'vitest';
import { audit, type Snapshot } from '../src/audit/consistency.js';

const now = new Date('2026-12-01T12:00:00Z');
const ago = (s: number) => new Date(now.getTime() - s * 1000);
const options = { now, graceSeconds: 30, stuckAfterSeconds: 120 };
const order = (id: string, status: Snapshot['orders'][number]['status'], updatedSecondsAgo = 300) => ({
  id,
  status,
  totalCents: 1000,
  currency: 'MXN',
  updatedAt: ago(updatedSecondsAgo),
});

const confirmedPaymentRefund = { orderId: 'o-4', status: 'REFUNDED', amountCents: 1000, currency: 'MXN' } as const;
const skuB = { sku: 'B', available: 1, reserved: 0 };

describe('consistency audit', () => {
  const consistent: Snapshot = {
    orders: [order('o-1', 'CONFIRMED'), order('o-2', 'REJECTED'), order('o-3', 'CANCELLED'), order('o-4', 'CANCELLED')],
    payments: [{ orderId: 'o-1', status: 'COMPLETED', amountCents: 1000, currency: 'MXN' }, confirmedPaymentRefund],
    reservations: [
      { orderId: 'o-1', status: 'RESERVED', lines: [{ sku: 'A', quantity: 2 }] },
      { orderId: 'o-2', status: 'REJECTED', lines: [{ sku: 'B', quantity: 9 }] },
      { orderId: 'o-3', status: 'RELEASED', lines: [{ sku: 'A', quantity: 1 }] },
    ],
    products: [{ sku: 'A', available: 8, reserved: 2 }, skuB],
  };

  it('accepts every legal end state of the saga', () => {
    const report = audit(consistent, options);
    expect(report.violations).toEqual([]);
    expect(report.byStatus).toEqual({ CONFIRMED: 1, REJECTED: 1, CANCELLED: 2 });
  });

  it('detects a confirmed order that was never charged and a cancelled one that kept the money', () => {
    const report = audit(
      {
        ...consistent,
        payments: [{ orderId: 'o-4', status: 'COMPLETED', amountCents: 1000, currency: 'MXN' }],
      },
      options,
    );
    expect(report.violations.map((v) => `${v.rule}:${v.subject}`)).toEqual(['payment-state:o-1', 'payment-state:o-4']);
  });

  it('detects wrong amounts, leaked stock and stuck sagas', () => {
    const report = audit(
      {
        ...consistent,
        orders: [...consistent.orders, order('o-5', 'PENDING', 600)],
        payments: [{ orderId: 'o-1', status: 'COMPLETED', amountCents: 999, currency: 'MXN' }, confirmedPaymentRefund],
        products: [{ sku: 'A', available: 7, reserved: 3 }, skuB],
      },
      options,
    );
    expect(report.violations.map((v) => v.rule).sort()).toEqual(['payment-amount', 'saga-stuck', 'stock-reserved']);
  });

  it('does not judge orders that are still settling', () => {
    const report = audit(
      { ...consistent, orders: [order('o-1', 'CONFIRMED', 5), order('o-6', 'PENDING', 10)], payments: [] },
      options,
    );
    expect(report.violations.filter((v) => v.rule !== 'stock-reserved')).toEqual([]);
    expect(report.skippedInFlight).toBe(2);
  });
});
