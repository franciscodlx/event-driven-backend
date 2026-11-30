<?php

declare(strict_types=1);

namespace Ordering\Domain\Event;

use Ordering\Domain\Money;
use Ordering\Domain\OrderId;
use Ordering\Domain\OrderItem;

final readonly class OrderPlaced implements OrderEvent
{
    /**
     * @param  list<OrderItem>  $items
     */
    public function __construct(
        public OrderId $id,
        public string $customerId,
        public array $items,
        public Money $total,
    ) {}

    public function orderId(): OrderId
    {
        return $this->id;
    }
}
