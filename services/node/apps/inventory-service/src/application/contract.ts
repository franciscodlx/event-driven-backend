import { z } from 'zod';

/** Wire contract of this service (source of truth: contracts/asyncapi.yaml). */
export const Topics = {
  inventoryCommands: 'inventory.commands',
  inventoryEvents: 'inventory.events',
} as const;

export const MessageTypes = {
  reserveStock: 'ReserveStock',
  releaseStock: 'ReleaseStock',
  stockReserved: 'StockReserved',
  stockReservationFailed: 'StockReservationFailed',
  stockReleased: 'StockReleased',
} as const;

export const ReserveStockPayload = z.object({
  orderId: z.string().uuid(),
  items: z.array(z.object({ sku: z.string().min(1), quantity: z.number().int().positive() })).min(1),
});

export const ReleaseStockPayload = z.object({
  orderId: z.string().uuid(),
  reason: z.string().min(1),
});
