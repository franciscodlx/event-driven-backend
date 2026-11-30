import {
  parsePayload,
  type Clock,
  type IdGenerator,
  type Logger,
  type Message,
  type MessageFactory,
  type MessageHandler,
  type Queryable,
  type UnitOfWork,
} from '@edb/messaging';
import { Reservation } from '../domain/reservation.js';
import type { ReservationRepository, StockRepository } from '../domain/ports.js';
import { allocate, normalizeLines } from '../domain/stock.js';
import { MessageTypes, ReleaseStockPayload, ReserveStockPayload, Topics } from './contract.js';

export interface StockHandlerDeps {
  stock: (db: Queryable) => StockRepository;
  reservations: (db: Queryable) => ReservationRepository;
  messages: MessageFactory;
  ids: IdGenerator;
  clock: Clock;
  logger: Logger;
}

function replyFor(reservation: Reservation, messages: MessageFactory, causedBy: Message): Message<object> {
  const { id, orderId, status, reason } = reservation.snapshot();
  return status === 'RESERVED'
    ? messages.create(MessageTypes.stockReserved, orderId, { orderId, reservationId: id }, causedBy)
    : messages.create(
        MessageTypes.stockReservationFailed,
        orderId,
        { orderId, reason: reason ?? 'rejected' },
        causedBy,
      );
}

/**
 * Reserves every line or none. One reservation per order makes repeated commands harmless:
 * the stored decision is re-announced instead of reserving twice.
 */
export class ReserveStockHandler implements MessageHandler {
  constructor(private readonly deps: StockHandlerDeps) {}

  async handle(message: Message, uow: UnitOfWork): Promise<void> {
    const command = parsePayload(ReserveStockPayload, message);
    const reservations = this.deps.reservations(uow.db);
    const now = this.deps.clock.now();

    const existing = await reservations.findByOrderId(command.orderId, { forUpdate: true });
    if (existing) {
      this.deps.logger.info(
        { orderId: command.orderId, status: existing.status },
        'Reservation already decided; re-announcing',
      );
      await uow.outbox.add(Topics.inventoryEvents, replyFor(existing, this.deps.messages, message));
      return;
    }

    const lines = normalizeLines(command.items);
    const stockRepository = this.deps.stock(uow.db);
    const stock = await stockRepository.lockBySkus(lines.map((l) => l.sku));
    const allocation = allocate(stock, lines);

    const reservation = allocation.ok
      ? Reservation.reserved(this.deps.ids.generate(), command.orderId, lines, now)
      : Reservation.rejected(this.deps.ids.generate(), command.orderId, lines, allocation.reason, now);

    if (allocation.ok) await stockRepository.save(stock);
    await reservations.insert(reservation);
    await uow.outbox.add(Topics.inventoryEvents, replyFor(reservation, this.deps.messages, message));
  }
}

/** Compensation: returns reserved units. Always answers StockReleased (idempotent). */
export class ReleaseStockHandler implements MessageHandler {
  constructor(private readonly deps: StockHandlerDeps) {}

  async handle(message: Message, uow: UnitOfWork): Promise<void> {
    const { orderId, reason } = parsePayload(ReleaseStockPayload, message);
    const reservations = this.deps.reservations(uow.db);
    const now = this.deps.clock.now();

    const reservation = await reservations.findByOrderId(orderId, { forUpdate: true });
    if (!reservation) {
      // Release overtook (or replaced) the reservation: leave a tombstone so it can never happen later.
      await reservations.insert(Reservation.tombstone(this.deps.ids.generate(), orderId, reason, now));
    } else {
      const toReturn = reservation.release(reason, now);
      if (toReturn.length > 0) {
        const stockRepository = this.deps.stock(uow.db);
        const stock = await stockRepository.lockBySkus(toReturn.map((l) => l.sku));
        for (const line of toReturn) stock.find((s) => s.sku === line.sku)?.release(line.quantity);
        await stockRepository.save(stock);
      }
      await reservations.update(reservation);
    }

    await uow.outbox.add(
      Topics.inventoryEvents,
      this.deps.messages.create(MessageTypes.stockReleased, orderId, { orderId }, message),
    );
  }
}
