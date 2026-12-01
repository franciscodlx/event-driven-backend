import { MessageFactory, uuidV7Generator } from '@edb/messaging';
import { FixedClock, silentLogger, unitOfWork } from '@edb/messaging/testing';
import { describe, expect, it } from 'vitest';
import { contractViolations, example } from '../../../test-support/contracts.js';
import { ReleaseStockHandler, ReserveStockHandler, type StockHandlerDeps } from '../src/application/stock-handlers.js';
import type { ReservationRepository, StockRepository } from '../src/domain/ports.js';
import type { Reservation } from '../src/domain/reservation.js';
import { StockItem } from '../src/domain/stock.js';

/** inventory-service against contracts/ (ADR-0008): consumes the canonical commands, produces valid replies. */
describe('inventory-service contract', () => {
  const stock = new Map([['SKU-001', { available: 10, reserved: 0 }]]);
  const reservations = new Map<string, Reservation>();
  const deps: StockHandlerDeps = {
    stock: (): StockRepository => ({
      lockBySkus: async (skus) =>
        skus.flatMap((sku) => {
          const row = stock.get(sku);
          return row ? [new StockItem(sku, row.available, row.reserved)] : [];
        }),
      save: async (items) => items.forEach((i) => stock.set(i.sku, { available: i.available, reserved: i.reserved })),
    }),
    reservations: (): ReservationRepository => ({
      findByOrderId: async (orderId) => reservations.get(orderId) ?? null,
      insert: async (r) => void reservations.set(r.snapshot().orderId, r),
      update: async (r) => void reservations.set(r.snapshot().orderId, r),
    }),
    messages: new MessageFactory('inventory-service', uuidV7Generator, new FixedClock()),
    ids: uuidV7Generator,
    clock: new FixedClock(),
    logger: silentLogger,
  };

  it('consumes ReserveStock/ReleaseStock v1 and produces StockReserved, StockReservationFailed and StockReleased', async () => {
    const uow = unitOfWork();
    const reserved = '01a22f50-0000-7000-8000-000000000011';
    const failed = example('ReserveStock', 1, '01a22f50-0000-7000-8000-000000000012');
    await new ReserveStockHandler(deps).handle(example('ReserveStock', 1, reserved), uow);
    await new ReserveStockHandler(deps).handle({ ...failed, payload: { ...failed.payload, items: [{ sku: 'SKU-001', quantity: 999 }] } }, uow);
    await new ReleaseStockHandler(deps).handle(example('ReleaseStock', 1, reserved), uow);

    expect(uow.outbox.types()).toEqual(['StockReserved', 'StockReservationFailed', 'StockReleased']);
    for (const { message } of uow.outbox.messages) expect(contractViolations(message), message.type).toEqual([]);
  });
});
