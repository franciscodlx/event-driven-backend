<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Persistence;

use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Messaging\Infrastructure\Database\DbTime;
use Ordering\Application\Monitoring\OrderingSnapshot;
use Ordering\Application\Monitoring\OrderingStats;
use Ordering\Domain\OrderStatus;

final readonly class DatabaseOrderingStats implements OrderingStats
{
    public function __construct(private ConnectionInterface $db) {}

    public function snapshot(DateTimeImmutable $now): OrderingSnapshot
    {
        $byStatus = array_fill_keys(array_map(static fn (OrderStatus $s) => $s->value, OrderStatus::cases()), 0);
        foreach ($this->db->table('orders')->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->get() as $row) {
            $byStatus[(string) $row->status] = (int) $row->total;
        }

        // Active sagas always have a step deadline; it is cleared when the saga ends.
        $sagas = $this->db->table('order_sagas')
            ->whereNotNull('deadline_at')
            ->selectRaw('COUNT(*) AS active')
            ->selectRaw('COUNT(*) FILTER (WHERE deadline_at <= ?) AS overdue', [DbTime::format($now)])
            ->first();

        return new OrderingSnapshot($byStatus, (int) ($sagas->active ?? 0), (int) ($sagas->overdue ?? 0));
    }
}
