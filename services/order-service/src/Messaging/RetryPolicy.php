<?php

declare(strict_types=1);

namespace Messaging;

use InvalidArgumentException;

/**
 * Exponential backoff with jitter: delay(n) = min(max, initial * multiplier^(n-1)) ± jitter.
 *
 * `attempt` is 1-based and refers to the attempt that just failed.
 */
final readonly class RetryPolicy
{
    public function __construct(
        public int $maxAttempts,
        public int $initialDelayMs,
        public float $multiplier = 2.0,
        public int $maxDelayMs = 30_000,
        public float $jitter = 0.2,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('maxAttempts must be >= 1');
        }
        if ($initialDelayMs < 0 || $maxDelayMs < $initialDelayMs) {
            throw new InvalidArgumentException('delays must satisfy 0 <= initialDelayMs <= maxDelayMs');
        }
        if ($multiplier < 1.0 || $jitter < 0.0 || $jitter > 1.0) {
            throw new InvalidArgumentException('multiplier must be >= 1 and jitter within [0, 1]');
        }
    }

    public function canRetry(int $attemptsMade): bool
    {
        return $attemptsMade < $this->maxAttempts;
    }

    public function delayMs(int $attempt): int
    {
        $base = (int) min($this->maxDelayMs, round($this->initialDelayMs * $this->multiplier ** max(0, $attempt - 1)));
        $spread = (int) round($base * $this->jitter);

        return max(0, $base + ($spread > 0 ? random_int(-$spread, $spread) : 0));
    }
}
