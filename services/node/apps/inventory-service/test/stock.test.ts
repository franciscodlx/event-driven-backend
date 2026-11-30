import { describe, expect, it } from 'vitest';
import { Reservation } from '../src/domain/reservation.js';
import { allocate, normalizeLines, StockItem } from '../src/domain/stock.js';

describe('stock allocation', () => {
  it('merges repeated SKUs and sorts them for a deterministic lock order', () => {
    expect(
      normalizeLines([
        { sku: 'B', quantity: 1 },
        { sku: 'A', quantity: 2 },
        { sku: 'B', quantity: 3 },
      ]),
    ).toEqual([
      { sku: 'A', quantity: 2 },
      { sku: 'B', quantity: 4 },
    ]);
  });

  it('is all-or-nothing', () => {
    const a = new StockItem('A', 5, 0);
    const b = new StockItem('B', 1, 0);
    expect(
      allocate(
        [a, b],
        [
          { sku: 'A', quantity: 2 },
          { sku: 'B', quantity: 2 },
        ],
      ),
    ).toEqual({
      ok: false,
      reason: 'insufficient stock for B',
    });
    expect([a.available, b.available]).toEqual([5, 1]);
  });

  it('reports unknown SKUs', () => {
    expect(allocate([], [{ sku: 'X', quantity: 1 }])).toEqual({ ok: false, reason: 'unknown SKU X' });
  });

  it('releasing a reservation twice returns stock only once', () => {
    const now = new Date();
    const reservation = Reservation.reserved('r', 'o', [{ sku: 'A', quantity: 2 }], now);
    expect(reservation.release('cancel', now)).toEqual([{ sku: 'A', quantity: 2 }]);
    expect(reservation.release('cancel', now)).toEqual([]);
  });
});
