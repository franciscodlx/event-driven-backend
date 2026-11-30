<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Persistence;

use Illuminate\Database\ConnectionInterface;
use Ordering\Application\Query\OrderQueries;

final readonly class DatabaseOrderQueries implements OrderQueries
{
    public function __construct(private ConnectionInterface $db) {}

    public function findOrder(string $orderId): ?array
    {
        $row = $this->db->table(DatabaseOrderRepository::TABLE.' as o')
            ->leftJoin(DatabaseOrderSagaRepository::TABLE.' as s', 's.order_id', '=', 'o.id')
            ->where('o.id', $orderId)
            ->first(['o.*', 's.state as saga_state', 's.deadline_at as saga_deadline_at', 's.history as saga_history']);

        if ($row === null) {
            return null;
        }

        return [
            'id' => $row->id,
            'customerId' => $row->customer_id,
            'status' => $row->status,
            'statusReason' => $row->status_reason,
            'total' => ['cents' => (int) $row->total_cents, 'currency' => $row->currency],
            'items' => json_decode((string) $row->items, true, flags: JSON_THROW_ON_ERROR),
            'placedAt' => $row->placed_at,
            'updatedAt' => $row->updated_at,
            'saga' => [
                'state' => $row->saga_state,
                'deadlineAt' => $row->saga_deadline_at,
                'history' => json_decode((string) ($row->saga_history ?? '[]'), true, flags: JSON_THROW_ON_ERROR),
            ],
        ];
    }
}
