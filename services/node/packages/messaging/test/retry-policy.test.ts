import { describe, expect, it } from 'vitest';
import { RetryPolicy } from '../src/retry-policy.js';

describe('RetryPolicy', () => {
  it('grows exponentially and caps the delay', () => {
    const policy = new RetryPolicy({ maxAttempts: 10, initialDelayMs: 100, maxDelayMs: 500, jitter: 0 });
    expect([1, 2, 3, 4, 5].map((n) => policy.delayMs(n))).toEqual([100, 200, 400, 500, 500]);
  });

  it('applies symmetric jitter', () => {
    const low = new RetryPolicy({ maxAttempts: 2, initialDelayMs: 1000, jitter: 0.2 }, () => 0);
    const high = new RetryPolicy({ maxAttempts: 2, initialDelayMs: 1000, jitter: 0.2 }, () => 1);
    expect([low.delayMs(1), high.delayMs(1)]).toEqual([800, 1200]);
  });

  it('allows retries until max attempts', () => {
    const policy = new RetryPolicy({ maxAttempts: 3, initialDelayMs: 0 });
    expect(policy.canRetry(2)).toBe(true);
    expect(policy.canRetry(3)).toBe(false);
  });

  it('rejects invalid configuration', () => {
    expect(() => new RetryPolicy({ maxAttempts: 0, initialDelayMs: 1 })).toThrow(RangeError);
  });
});
