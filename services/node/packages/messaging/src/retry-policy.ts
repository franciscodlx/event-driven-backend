export interface RetryPolicyOptions {
  maxAttempts: number;
  initialDelayMs: number;
  multiplier?: number;
  maxDelayMs?: number;
  jitter?: number;
}

/**
 * Exponential backoff with jitter: delay(n) = min(max, initial * multiplier^(n-1)) ± jitter.
 * `attempt` is 1-based and refers to the attempt that just failed.
 */
export class RetryPolicy {
  readonly maxAttempts: number;
  private readonly initialDelayMs: number;
  private readonly multiplier: number;
  private readonly maxDelayMs: number;
  private readonly jitter: number;

  constructor(
    options: RetryPolicyOptions,
    private readonly random: () => number = Math.random,
  ) {
    const { maxAttempts, initialDelayMs, multiplier = 2, maxDelayMs = 30_000, jitter = 0.2 } = options;
    if (maxAttempts < 1) throw new RangeError('maxAttempts must be >= 1');
    if (initialDelayMs < 0 || maxDelayMs < initialDelayMs)
      throw new RangeError('require 0 <= initialDelayMs <= maxDelayMs');
    if (multiplier < 1 || jitter < 0 || jitter > 1)
      throw new RangeError('multiplier must be >= 1 and jitter within [0, 1]');
    this.maxAttempts = maxAttempts;
    this.initialDelayMs = initialDelayMs;
    this.multiplier = multiplier;
    this.maxDelayMs = maxDelayMs;
    this.jitter = jitter;
  }

  canRetry(attemptsMade: number): boolean {
    return attemptsMade < this.maxAttempts;
  }

  delayMs(attempt: number): number {
    const base = Math.min(
      this.maxDelayMs,
      Math.round(this.initialDelayMs * this.multiplier ** Math.max(0, attempt - 1)),
    );
    const spread = Math.round(base * this.jitter);
    return Math.max(0, base + Math.round((this.random() * 2 - 1) * spread));
  }
}
