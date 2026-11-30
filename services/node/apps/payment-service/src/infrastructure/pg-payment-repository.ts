import type { Queryable } from '@edb/messaging';
import { Payment, type PaymentStatus } from '../domain/payment.js';
import type { PaymentRepository } from '../domain/ports.js';

interface PaymentRow {
  id: string;
  order_id: string;
  customer_id: string;
  amount_cents: string;
  currency: string;
  status: PaymentStatus;
  transaction_id: string | null;
  failure_reason: string | null;
  created_at: Date;
  updated_at: Date;
}

const toDomain = (row: PaymentRow): Payment =>
  Payment.restore({
    id: row.id,
    orderId: row.order_id,
    customerId: row.customer_id,
    amountCents: Number(row.amount_cents),
    currency: row.currency,
    status: row.status,
    transactionId: row.transaction_id,
    failureReason: row.failure_reason,
    createdAt: row.created_at,
    updatedAt: row.updated_at,
  });

export class PgPaymentRepository implements PaymentRepository {
  constructor(private readonly db: Queryable) {}

  async findByOrderId(orderId: string, options: { forUpdate?: boolean } = {}): Promise<Payment | null> {
    const { rows } = await this.db.query<PaymentRow>(
      `SELECT * FROM payments WHERE order_id = $1 ${options.forUpdate ? 'FOR UPDATE' : ''}`,
      [orderId],
    );
    return rows[0] ? toDomain(rows[0]) : null;
  }

  async insert(payment: Payment): Promise<void> {
    const p = payment.snapshot();
    await this.db.query(
      `INSERT INTO payments (id, order_id, customer_id, amount_cents, currency, status, transaction_id, failure_reason, created_at, updated_at)
       VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)`,
      [
        p.id,
        p.orderId,
        p.customerId,
        p.amountCents,
        p.currency,
        p.status,
        p.transactionId,
        p.failureReason,
        p.createdAt,
        p.updatedAt,
      ],
    );
  }

  async update(payment: Payment): Promise<void> {
    const p = payment.snapshot();
    await this.db.query(`UPDATE payments SET status = $2, updated_at = $3 WHERE id = $1`, [
      p.id,
      p.status,
      p.updatedAt,
    ]);
  }
}
