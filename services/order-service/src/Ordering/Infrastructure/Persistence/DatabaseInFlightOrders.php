<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Persistence;

use Illuminate\Database\ConnectionInterface;
use Ordering\Application\Admission\InFlightOrders;

/**
 * Active sagas always have a step deadline (cleared when they end), so the count is an index scan on
 * order_sagas.deadline_at.
 */
final readonly class DatabaseInFlightOrders implements InFlightOrders
{
    public function __construct(private ConnectionInterface $db) {}

    public function count(): int
    {
        return $this->db->table('order_sagas')->whereNotNull('deadline_at')->count();
    }
}
