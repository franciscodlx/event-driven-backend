import type { IdGenerator } from '@edb/messaging';
import {
  GatewayUnavailableError,
  type ChargeRequest,
  type ChargeResult,
  type PaymentGateway,
} from '../domain/ports.js';

export interface SimulatedGatewayOptions {
  /** Charges above this amount are declined with "insufficient_funds". */
  approvalLimitCents: number;
  /** How many times "cust-flaky" fails before succeeding (exercises consumer retries). */
  flakyFailures: number;
}

/**
 * Stand-in for a real PSP, honouring idempotency keys like Stripe/Adyen do.
 * Scenario triggers (customerId):
 *   - cust-flaky         → transient failures, then success   (retries with backoff)
 *   - cust-gateway-down  → always unavailable                  (DLQ → saga timeout → compensation)
 * Plus a global outage switch (`setOutage`), exposed over HTTP in dev to exercise DLQ replay:
 * fail while it is on, then replay the parked commands once it is off.
 */
export class SimulatedPaymentGateway implements PaymentGateway {
  private readonly charges = new Map<string, ChargeResult>();
  private readonly attempts = new Map<string, number>();
  private outage = false;

  constructor(
    private readonly options: SimulatedGatewayOptions,
    private readonly ids: IdGenerator,
  ) {}

  async charge(request: ChargeRequest): Promise<ChargeResult> {
    const previous = this.charges.get(request.idempotencyKey);
    if (previous) return previous;

    if (this.outage) throw new GatewayUnavailableError('payment provider outage (simulated)');
    if (request.customerId === 'cust-gateway-down') throw new GatewayUnavailableError('payment provider unavailable');

    if (request.customerId === 'cust-flaky') {
      const attempt = (this.attempts.get(request.idempotencyKey) ?? 0) + 1;
      this.attempts.set(request.idempotencyKey, attempt);
      if (attempt <= this.options.flakyFailures) {
        throw new GatewayUnavailableError(`provider timeout (attempt ${attempt}/${this.options.flakyFailures})`);
      }
    }

    const result: ChargeResult =
      request.amountCents > this.options.approvalLimitCents
        ? { status: 'declined', reason: 'insufficient_funds' }
        : { status: 'approved', transactionId: `txn_${this.ids.generate()}` };
    this.charges.set(request.idempotencyKey, result);
    return result;
  }

  get isInOutage(): boolean {
    return this.outage;
  }

  setOutage(enabled: boolean): void {
    this.outage = enabled;
  }

  async refund(): Promise<void> {
    // Always succeeds in the simulation; a real adapter would forward the idempotency key.
  }
}
