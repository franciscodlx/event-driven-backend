<?php

declare(strict_types=1);

namespace Ordering\Application\Query;

/**
 * Read side (CQRS-lite): returns view models straight from storage, bypassing the aggregates.
 */
interface OrderQueries
{
    /**
     * @return array<string, mixed>|null
     */
    public function findOrder(string $orderId): ?array;
}
