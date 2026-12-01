<?php

declare(strict_types=1);

namespace Ordering\Application\Monitoring;

/**
 * Point-in-time business health of the ordering context.
 */
final readonly class OrderingSnapshot
{
    /**
     * @param  array<string, int>  $ordersByStatus  every OrderStatus value, zero included
     */
    public function __construct(
        public array $ordersByStatus,
        /** Sagas still waiting for a reply (non-terminal). */
        public int $activeSagas,
        /** Sagas whose step deadline already passed: should be expired within seconds by `saga:expire`. */
        public int $overdueSagas,
    ) {}
}
