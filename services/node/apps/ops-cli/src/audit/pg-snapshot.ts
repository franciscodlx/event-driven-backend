import pg from 'pg';
import type { Snapshot } from './consistency.js';

export interface AuditDatabases {
  orders: string;
  payments: string;
  inventory: string;
}

/**
 * Reads the three service databases (read-only). An operations tool may look across services'
 * stores; services themselves never do (database per service, ADR-0009).
 */
export async function readSnapshot(urls: AuditDatabases, since: Date): Promise<Snapshot> {
  const query = async <T extends pg.QueryResultRow>(url: string, sql: string, params: unknown[] = []): Promise<T[]> => {
    const client = new pg.Client({ connectionString: url, application_name: 'ops-cli-audit' });
    await client.connect();
    try {
      await client.query('SET default_transaction_read_only = on');
      return (await client.query<T>(sql, params)).rows;
    } finally {
      await client.end();
    }
  };

  const orders = await query<{ id: string; status: string; total: string; currency: string; updated: Date }>(
    urls.orders,
    `SELECT id, status, total_cents AS total, currency, updated_at AS updated FROM orders WHERE placed_at >= $1`,
    [since],
  );
  const ids = orders.map((o) => o.id);
  const [payments, reservations, products] = await Promise.all([
    query<{ order_id: string; status: string; amount_cents: string; currency: string }>(
      urls.payments,
      `SELECT order_id, status, amount_cents, currency FROM payments WHERE order_id = ANY($1::uuid[])`,
      [ids],
    ),
    query<{ order_id: string; status: string; lines: { sku: string; quantity: number }[] }>(
      urls.inventory,
      `SELECT order_id, status, lines FROM reservations`,
    ),
    query<{ sku: string; available: number; reserved: number }>(
      urls.inventory,
      `SELECT sku, available, reserved FROM products`,
    ),
  ]);

  return {
    orders: orders.map((o) => ({
      id: o.id,
      status: o.status as Snapshot['orders'][number]['status'],
      totalCents: Number(o.total),
      currency: o.currency,
      updatedAt: o.updated,
    })),
    payments: payments.map((p) => ({
      orderId: p.order_id,
      status: p.status as Snapshot['payments'][number]['status'],
      amountCents: Number(p.amount_cents),
      currency: p.currency,
    })),
    reservations: reservations.map((r) => ({
      orderId: r.order_id,
      status: r.status as Snapshot['reservations'][number]['status'],
      lines: r.lines,
    })),
    products,
  };
}
