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

export const ProcessPaymentPayload = z.object({
  orderId: z.string().uuid(),
  customerId: z.string().min(1),
  amountCents: z.number().int().nonnegative(),
  currency: z.string().regex(/^[A-Z]{3}$/),
});
export type ProcessPaymentPayload = z.infer<typeof ProcessPaymentPayload>;

export const RefundPaymentPayload = z.object({
  orderId: z.string().uuid(),
  reason: z.string().min(1),
});
