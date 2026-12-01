<?php

declare(strict_types=1);

namespace Messaging\Outbox;

/**
 * Point-in-time health of an outbox table.
 */
final readonly class OutboxStats
{
    public function __construct(
        /** Messages waiting to be published (including the ones scheduled for a retry). */
        public int $pending,
        /** Messages that exhausted their retries and need manual intervention. */
        public int $failed,
        /** Age of the oldest pending message; 0 when there is none. A growing value means the relay is stuck. */
        public float $oldestPendingAgeSeconds,
    ) {}
}
