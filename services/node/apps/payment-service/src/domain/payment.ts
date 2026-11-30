export type PaymentStatus = 'COMPLETED' | 'DECLINED' | 'REFUNDED';

export interface PaymentSnapshot {
  readonly id: string;
  readonly orderId: string;
  readonly customerId: string;
  readonly amountCents: number;
  readonly currency: string;
  readonly status: PaymentStatus;
  readonly transactionId: string | null;
  readonly failureReason: string | null;
  readonly createdAt: Date;
  readonly updatedAt: Date;
}

interface NewPayment {
  id: string;
  orderId: string;
  customerId: string;
  amountCents: number;
  currency: string;
  now: Date;
}

export class PaymentNotRefundableError extends Error {
  override readonly name = 'PaymentNotRefundableError';
}

/** Aggregate: one payment attempt per order. */
export class Payment {
  private constructor(private state: PaymentSnapshot) {}

  static approved(input: NewPayment & { transactionId: string }): Payment {
    return new Payment({
      ...Payment.base(input),
      status: 'COMPLETED',
      transactionId: input.transactionId,
      failureReason: null,
    });
  }

  static declined(input: NewPayment & { reason: string }): Payment {
    return new Payment({
      ...Payment.base(input),
      status: 'DECLINED',
      transactionId: null,
      failureReason: input.reason,
    });
  }

  static restore(snapshot: PaymentSnapshot): Payment {
    return new Payment(snapshot);
  }

  get id(): string {
    return this.state.id;
  }

  get orderId(): string {
    return this.state.orderId;
  }

  get status(): PaymentStatus {
    return this.state.status;
  }

  get isRefundable(): boolean {
    return this.state.status === 'COMPLETED';
  }

  refund(now: Date): void {
    if (!this.isRefundable) throw new PaymentNotRefundableError(`Payment ${this.id} is ${this.state.status}`);
    this.state = { ...this.state, status: 'REFUNDED', updatedAt: now };
  }

  snapshot(): PaymentSnapshot {
    return this.state;
  }

  private static base({ id, orderId, customerId, amountCents, currency, now }: NewPayment) {
    if (!Number.isInteger(amountCents) || amountCents < 0)
      throw new RangeError('amountCents must be a non-negative integer');
    return { id, orderId, customerId, amountCents, currency, createdAt: now, updatedAt: now };
  }
}
