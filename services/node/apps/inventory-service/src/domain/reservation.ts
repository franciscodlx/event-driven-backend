import type { StockLine } from './stock.js';

export type ReservationStatus = 'RESERVED' | 'REJECTED' | 'RELEASED';

export interface ReservationSnapshot {
  readonly id: string;
  readonly orderId: string;
  readonly status: ReservationStatus;
  readonly lines: readonly StockLine[];
  readonly reason: string | null;
  readonly createdAt: Date;
  readonly updatedAt: Date;
}

/**
 * Stock held for one order. A RELEASED reservation is also created as a tombstone when a
 * release arrives first, so a late ReserveStock for a cancelled order is refused.
 */
export class Reservation {
  private constructor(private state: ReservationSnapshot) {}

  static reserved(id: string, orderId: string, lines: readonly StockLine[], now: Date): Reservation {
    return new Reservation({ id, orderId, status: 'RESERVED', lines, reason: null, createdAt: now, updatedAt: now });
  }

  static rejected(id: string, orderId: string, lines: readonly StockLine[], reason: string, now: Date): Reservation {
    return new Reservation({ id, orderId, status: 'REJECTED', lines, reason, createdAt: now, updatedAt: now });
  }

  static tombstone(id: string, orderId: string, reason: string, now: Date): Reservation {
    return new Reservation({ id, orderId, status: 'RELEASED', lines: [], reason, createdAt: now, updatedAt: now });
  }

  static restore(snapshot: ReservationSnapshot): Reservation {
    return new Reservation(snapshot);
  }

  get id(): string {
    return this.state.id;
  }

  get status(): ReservationStatus {
    return this.state.status;
  }

  get reason(): string | null {
    return this.state.reason;
  }

  /** Releases the reservation and returns the lines whose stock must go back. Idempotent. */
  release(reason: string, now: Date): readonly StockLine[] {
    if (this.state.status === 'RELEASED') return [];
    const toReturn = this.state.status === 'RESERVED' ? this.state.lines : [];
    this.state = { ...this.state, status: 'RELEASED', reason, updatedAt: now };
    return toReturn;
  }

  snapshot(): ReservationSnapshot {
    return this.state;
  }
}
