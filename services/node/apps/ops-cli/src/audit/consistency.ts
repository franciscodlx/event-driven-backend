/**
 * Cross-service consistency audit of the order saga (ADR-0009). Pure: it receives snapshots of the
 * three databases and returns every broken invariant, so it can be unit-tested and reused by any
 * reader (SQL today, an analytics export tomorrow).
 *
 * Eventual consistency is the norm, so orders that changed within `graceSeconds` are not judged yet.
 */
export type OrderStatus = 'PENDING' | 'CONFIRMED' | 'REJECTED' | 'CANCELLED';
export type PaymentStatus = 'COMPLETED' | 'DECLINED' | 'REFUNDED';
export type ReservationStatus = 'RESERVED' | 'REJECTED' | 'RELEASED';

export interface OrderRow {
  id: string;
  status: OrderStatus;
  totalCents: number;
  currency: string;
  updatedAt: Date;
}
export interface PaymentRow {
  orderId: string;
  status: PaymentStatus;
  amountCents: number;
  currency: string;
}
export interface ReservationRow {
  orderId: string;
  status: ReservationStatus;
  lines: { sku: string; quantity: number }[];
}
export interface ProductRow {
  sku: string;
  available: number;
  reserved: number;
}

export interface Snapshot {
  orders: OrderRow[];
  payments: PaymentRow[];
  reservations: ReservationRow[];
  products: ProductRow[];
}

export interface Violation {
  rule: string;
  subject: string;
  detail: string;
}

export interface AuditReport {
  checkedOrders: number;
  skippedInFlight: number;
  byStatus: Record<string, number>;
  violations: Violation[];
}

/** What each final order status allows on the participants' side ("none" = no row). */
const ALLOWED: Record<Exclude<OrderStatus, 'PENDING'>, { payment: string[]; reservation: string[] }> = {
  // Charged once for the full amount, stock held.
  CONFIRMED: { payment: ['COMPLETED'], reservation: ['RESERVED'] },
  // Stock failed first: nothing charged, nothing held.
  REJECTED: { payment: ['none'], reservation: ['REJECTED', 'none'] },
  // Compensated: never charged, declined or refunded; stock never held, refused or released.
  CANCELLED: { payment: ['none', 'DECLINED', 'REFUNDED'], reservation: ['none', 'REJECTED', 'RELEASED'] },
};

export function audit(
  snapshot: Snapshot,
  options: { now: Date; graceSeconds: number; stuckAfterSeconds: number },
): AuditReport {
  const payments = new Map(snapshot.payments.map((p) => [p.orderId, p]));
  const reservations = new Map(snapshot.reservations.map((r) => [r.orderId, r]));
  const violations: Violation[] = [];
  const byStatus: Record<string, number> = {};
  let skippedInFlight = 0;

  for (const order of snapshot.orders) {
    byStatus[order.status] = (byStatus[order.status] ?? 0) + 1;
    const age = (options.now.getTime() - order.updatedAt.getTime()) / 1000;

    if (order.status === 'PENDING') {
      if (age > options.stuckAfterSeconds)
        violations.push({ rule: 'saga-stuck', subject: order.id, detail: `PENDING for ${Math.round(age)} s` });
      else skippedInFlight++;
      continue;
    }
    if (age < options.graceSeconds) {
      skippedInFlight++; // compensations may still be travelling
      continue;
    }

    const payment = payments.get(order.id);
    const reservation = reservations.get(order.id);
    const allowed = ALLOWED[order.status];
    const paymentStatus = payment?.status ?? 'none';
    const reservationStatus = reservation?.status ?? 'none';

    if (!allowed.payment.includes(paymentStatus))
      violations.push({
        rule: 'payment-state',
        subject: order.id,
        detail: `order ${order.status} but payment ${paymentStatus}`,
      });
    if (!allowed.reservation.includes(reservationStatus))
      violations.push({
        rule: 'reservation-state',
        subject: order.id,
        detail: `order ${order.status} but reservation ${reservationStatus}`,
      });
    if (payment && (payment.amountCents !== order.totalCents || payment.currency !== order.currency))
      violations.push({
        rule: 'payment-amount',
        subject: order.id,
        detail: `charged ${payment.amountCents} ${payment.currency}, order total ${order.totalCents} ${order.currency}`,
      });
  }

  // Stock held must match the reservations that hold it — globally, not only in the audited window.
  const held = new Map<string, number>();
  for (const r of snapshot.reservations)
    if (r.status === 'RESERVED') for (const l of r.lines) held.set(l.sku, (held.get(l.sku) ?? 0) + l.quantity);
  for (const p of snapshot.products) {
    if (p.available < 0 || p.reserved < 0)
      violations.push({
        rule: 'stock-negative',
        subject: p.sku,
        detail: `available ${p.available}, reserved ${p.reserved}`,
      });
    const expected = held.get(p.sku) ?? 0;
    if (p.reserved !== expected)
      violations.push({
        rule: 'stock-reserved',
        subject: p.sku,
        detail: `reserved ${p.reserved}, active reservations hold ${expected}`,
      });
  }

  return { checkedOrders: snapshot.orders.length - skippedInFlight, skippedInFlight, byStatus, violations };
}
