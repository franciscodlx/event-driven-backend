import type { Queryable } from '@edb/messaging';
import { Reservation, type ReservationStatus } from '../domain/reservation.js';
import type { ReservationRepository, StockRepository } from '../domain/ports.js';
import { StockItem, type StockLine } from '../domain/stock.js';

export class PgStockRepository implements StockRepository {
  constructor(private readonly db: Queryable) {}

  async lockBySkus(skus: readonly string[]): Promise<StockItem[]> {
    const { rows } = await this.db.query<{ sku: string; available: number; reserved: number }>(
      'SELECT sku, available, reserved FROM products WHERE sku = ANY($1::text[]) ORDER BY sku FOR UPDATE',
      [skus],
    );
    return rows.map((r) => new StockItem(r.sku, r.available, r.reserved));
  }

  async save(items: readonly StockItem[]): Promise<void> {
    for (const item of items) {
      await this.db.query('UPDATE products SET available = $2, reserved = $3, updated_at = now() WHERE sku = $1', [
        item.sku,
        item.available,
        item.reserved,
      ]);
    }
  }
}

interface ReservationRow {
  id: string;
  order_id: string;
  status: ReservationStatus;
  lines: StockLine[];
  reason: string | null;
  created_at: Date;
  updated_at: Date;
}

export class PgReservationRepository implements ReservationRepository {
  constructor(private readonly db: Queryable) {}

  async findByOrderId(orderId: string, options: { forUpdate?: boolean } = {}): Promise<Reservation | null> {
    const { rows } = await this.db.query<ReservationRow>(
      `SELECT * FROM reservations WHERE order_id = $1 ${options.forUpdate ? 'FOR UPDATE' : ''}`,
      [orderId],
    );
    const row = rows[0];
    return row
      ? Reservation.restore({
          id: row.id,
          orderId: row.order_id,
          status: row.status,
          lines: row.lines,
          reason: row.reason,
          createdAt: row.created_at,
          updatedAt: row.updated_at,
        })
      : null;
  }

  async insert(reservation: Reservation): Promise<void> {
    const r = reservation.snapshot();
    await this.db.query(
      `INSERT INTO reservations (order_id, id, status, lines, reason, created_at, updated_at) VALUES ($1, $2, $3, $4, $5, $6, $7)`,
      [r.orderId, r.id, r.status, JSON.stringify(r.lines), r.reason, r.createdAt, r.updatedAt],
    );
  }

  async update(reservation: Reservation): Promise<void> {
    const r = reservation.snapshot();
    await this.db.query('UPDATE reservations SET status = $2, reason = $3, updated_at = $4 WHERE order_id = $1', [
      r.orderId,
      r.status,
      r.reason,
      r.updatedAt,
    ]);
  }
}
