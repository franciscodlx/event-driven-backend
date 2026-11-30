<?php

declare(strict_types=1);

namespace Ordering\Infrastructure\Persistence;

use Illuminate\Database\ConnectionInterface;
use Messaging\Infrastructure\Database\DbTime;
use Messaging\Support\Clock;
use Ordering\Domain\Exception\OrderNotFound;
use Ordering\Domain\Money;
use Ordering\Domain\Order;
use Ordering\Domain\OrderId;
use Ordering\Domain\OrderItem;
use Ordering\Domain\OrderRepository;
use Ordering\Domain\OrderStatus;

final readonly class DatabaseOrderRepository implements OrderRepository
{
    public const string TABLE = 'orders';

    public function __construct(
        private ConnectionInterface $db,
        private Clock $clock,
    ) {}

    public function add(Order $order): void
    {
        $this->db->table(self::TABLE)->insert([
            'id' => $order->id->value,
            'customer_id' => $order->customerId,
            'status' => $order->status()->value,
            'status_reason' => $order->statusReason(),
            'total_cents' => $order->total->cents,
            'currency' => $order->total->currency,
            'items' => json_encode(array_map(static fn (OrderItem $i) => [
                'sku' => $i->sku,
                'quantity' => $i->quantity,
                'unitPriceCents' => $i->unitPrice->cents,
            ], $order->items()), JSON_THROW_ON_ERROR),
            'placed_at' => DbTime::format($order->placedAt),
            'updated_at' => DbTime::format($this->clock->now()),
        ]);
    }

    public function save(Order $order): void
    {
        $this->db->table(self::TABLE)->where('id', $order->id->value)->update([
            'status' => $order->status()->value,
            'status_reason' => $order->statusReason(),
            'updated_at' => DbTime::format($this->clock->now()),
        ]);
    }

    public function get(OrderId $id): Order
    {
        $row = $this->db->table(self::TABLE)->where('id', $id->value)->first() ?? throw OrderNotFound::withId($id);
        $currency = (string) $row->currency;

        /** @var list<array{sku: string, quantity: int, unitPriceCents: int}> $items */
        $items = json_decode((string) $row->items, true, flags: JSON_THROW_ON_ERROR);

        return Order::reconstitute(
            id: $id,
            customerId: (string) $row->customer_id,
            items: array_map(static fn (array $i) => new OrderItem($i['sku'], $i['quantity'], new Money($i['unitPriceCents'], $currency)), $items),
            total: new Money((int) $row->total_cents, $currency),
            status: OrderStatus::from((string) $row->status),
            statusReason: $row->status_reason,
            placedAt: DbTime::parse((string) $row->placed_at),
        );
    }
}
