import type { Payment } from './payment.js';

export interface PaymentRepository {
  /** `forUpdate` locks the row until the transaction ends. */
  findByOrderId(orderId: string, options?: { forUpdate?: boolean }): Promise<Payment | null>;
  insert(payment: Payment): Promise<void>;
  update(payment: Payment): Promise<void>;
}

export interface ChargeRequest {
  /** Forwarded to the provider so a retried charge is never applied twice. */
  idempotencyKey: string;
  customerId: string;
  amountCents: number;
  currency: string;
}

export type ChargeResult = { status: 'approved'; transactionId: string } | { status: 'declined'; reason: string };

export interface PaymentGateway {
  charge(request: ChargeRequest): Promise<ChargeResult>;
  refund(request: { idempotencyKey: string; transactionId: string; amountCents: number }): Promise<void>;
}

/** Transient provider failure (timeout, 5xx…): the consumer retries with backoff. */
export class GatewayUnavailableError extends Error {
  override readonly name = 'GatewayUnavailableError';
}
