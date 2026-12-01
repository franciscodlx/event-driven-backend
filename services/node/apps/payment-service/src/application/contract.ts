import { Upcasters } from '@edb/messaging';
import { z } from 'zod';

/** Wire contract of this service (source of truth: contracts/asyncapi.yaml). */
export const Topics = {
  paymentCommands: 'payment.commands',
  paymentEvents: 'payment.events',
} as const;

export const MessageTypes = {
  processPayment: 'ProcessPayment',
  refundPayment: 'RefundPayment',
  paymentCompleted: 'PaymentCompleted',
  paymentFailed: 'PaymentFailed',
  paymentRefunded: 'PaymentRefunded',
} as const;

/** ProcessPayment v2 (latest): money as one value object. v1 arrives upcast (see `upcasters`). */
export const ProcessPaymentPayload = z.object({
  orderId: z.string().uuid(),
  customerId: z.string().min(1),
  amount: z.object({
    cents: z.number().int().nonnegative(),
    currency: z.string().regex(/^[A-Z]{3}$/),
  }),
});
export type ProcessPaymentPayload = z.infer<typeof ProcessPaymentPayload>;

/**
 * Old contract versions this service still accepts (contracts/README.md · ADR-0008). Keep a step
 * until no producer emits it and no DLQ/retention holds it.
 */
export const upcasters = new Upcasters().register(
  MessageTypes.processPayment,
  1,
  ({ amountCents, currency, ...rest }) => ({
    ...rest,
    amount: { cents: amountCents, currency },
  }),
);

export const RefundPaymentPayload = z.object({
  orderId: z.string().uuid(),
  reason: z.string().min(1),
});
