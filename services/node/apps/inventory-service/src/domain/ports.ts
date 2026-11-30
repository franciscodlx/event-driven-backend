import type { Reservation } from './reservation.js';
import type { StockItem } from './stock.js';

export interface StockRepository {
  /** Locks the rows (FOR UPDATE) in SKU order. Unknown SKUs are simply absent from the result. */
  lockBySkus(skus: readonly string[]): Promise<StockItem[]>;
  save(items: readonly StockItem[]): Promise<void>;
}

export interface ReservationRepository {
  findByOrderId(orderId: string, options?: { forUpdate?: boolean }): Promise<Reservation | null>;
  insert(reservation: Reservation): Promise<void>;
  update(reservation: Reservation): Promise<void>;
}
