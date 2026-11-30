import { MessageFactory } from '@edb/messaging';
import { FixedClock, SequentialIds, silentLogger, testMessage, unitOfWork } from '@edb/messaging/testing';
import { beforeEach, describe, expect, it } from 'vitest';
import { ReleaseStockHandler, ReserveStockHandler, type StockHandlerDeps } from '../src/application/stock-handlers.js';
import type { ReservationRepository, StockRepository } from '../src/domain/ports.js';
import type { Reservation } from '../src/domain/reservation.js';
import { StockItem } from '../src/domain/stock.js';

class InMemoryStock implements StockRepository {
  constructor(readonly items: Map<string, { available: number; reserved: number }>) {}
  async lockBySkus(skus: readonly string[]) {
    return skus.flatMap((sku) => {
      const row = this.items.get(sku);
      return row ? [new StockItem(sku, row.available, row.reserved)] : [];
    });
  }
  async save(items: readonly StockItem[]) {
    for (const i of items) this.items.set(i.sku, { available: i.available, reserved: i.reserved });
  }
}

class InMemoryReservations implements ReservationRepository {
  readonly rows = new Map<string, Reservation>();
  async findByOrderId(orderId: string) {
    return this.rows.get(orderId) ?? null;
  }
  async insert(r: Reservation) {
    if (this.rows.has(r.snapshot().orderId)) throw new Error('duplicate key');
    this.rows.set(r.snapshot().orderId, r);
  }
  async update(r: Reservation) {
    this.rows.set(r.snapshot().orderId, r);
  }
}

const ORDER = '0190c5a4-7b7e-7000-8000-000000000001';
const reserve = (items = [{ sku: 'SKU-1', quantity: 2 }]) =>
  testMessage('ReserveStock', ORDER, { orderId: ORDER, items });
const release = () => testMessage('ReleaseStock', ORDER, { orderId: ORDER, reason: 'payment failed' });

describe('stock handlers', () => {
  let stock: InMemoryStock;
  let reservations: InMemoryReservations;
  let deps: StockHandlerDeps;

  beforeEach(() => {
    stock = new InMemoryStock(new Map([['SKU-1', { available: 5, reserved: 0 }]]));
    reservations = new InMemoryReservations();
    const ids = new SequentialIds();
    deps = {
      stock: () => stock,
      reservations: () => reservations,
      messages: new MessageFactory('inventory-service', ids, new FixedClock()),
      ids,
      clock: new FixedClock(),
      logger: silentLogger,
    };
  });

  it('reserves stock and replies StockReserved', async () => {
    const uow = unitOfWork();
    await new ReserveStockHandler(deps).handle(reserve(), uow);

    expect(stock.items.get('SKU-1')).toEqual({ available: 3, reserved: 2 });
    expect(uow.outbox.last()).toMatchObject({ type: 'StockReserved', aggregateId: ORDER });
  });

  it('rejects when stock is insufficient without touching it', async () => {
    const uow = unitOfWork();
    await new ReserveStockHandler(deps).handle(reserve([{ sku: 'SKU-1', quantity: 9 }]), uow);

    expect(stock.items.get('SKU-1')).toEqual({ available: 5, reserved: 0 });
    expect(uow.outbox.last()).toMatchObject({
      type: 'StockReservationFailed',
      payload: { reason: 'insufficient stock for SKU-1' },
    });
  });

  it('re-announces the decision instead of reserving twice', async () => {
    const handler = new ReserveStockHandler(deps);
    await handler.handle(reserve(), unitOfWork());
    const uow = unitOfWork();
    await handler.handle(reserve(), uow);

    expect(stock.items.get('SKU-1')).toEqual({ available: 3, reserved: 2 });
    expect(uow.outbox.types()).toEqual(['StockReserved']);
  });

  it('release returns stock once and is idempotent', async () => {
    await new ReserveStockHandler(deps).handle(reserve(), unitOfWork());
    const handler = new ReleaseStockHandler(deps);
    const uow = unitOfWork();
    await handler.handle(release(), uow);
    await handler.handle(release(), uow);

    expect(stock.items.get('SKU-1')).toEqual({ available: 5, reserved: 0 });
    expect(uow.outbox.types()).toEqual(['StockReleased', 'StockReleased']);
  });

  it('a release that overtakes the reservation leaves a tombstone that blocks it', async () => {
    await new ReleaseStockHandler(deps).handle(release(), unitOfWork());
    const uow = unitOfWork();
    await new ReserveStockHandler(deps).handle(reserve(), uow);

    expect(stock.items.get('SKU-1')).toEqual({ available: 5, reserved: 0 });
    expect(uow.outbox.last().type).toBe('StockReservationFailed');
  });
});
