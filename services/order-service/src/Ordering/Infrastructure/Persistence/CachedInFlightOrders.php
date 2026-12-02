<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Persistence;

use Ordering\Application\Admission\InFlightOrders;

/**
 * Reuses the last count for a short while. With Octane workers this object lives across requests, so the
 * admission check costs one COUNT per worker every `ttlMs` instead of one per order. Slightly stale is
 * fine: work in progress moves slowly compared to the TTL.
 */
final class CachedInFlightOrders implements InFlightOrders
{
    private int $value = 0;

    private float $expiresAtMs = 0.0;

    public function __construct(
        private readonly InFlightOrders $inner,
        private readonly int $ttlMs = 250,
    ) {}

    public function count(): int
    {
        $now = hrtime(true) / 1e6;
        if ($now >= $this->expiresAtMs) {
            $this->value = $this->inner->count();
            $this->expiresAtMs = $now + $this->ttlMs;
        }

        return $this->value;
    }
}
