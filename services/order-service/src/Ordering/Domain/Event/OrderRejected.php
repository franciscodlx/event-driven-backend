<?php

declare(strict_types=1);

namespace Ordering\Domain\Event;

use Ordering\Domain\OrderId;

final readonly class OrderRejected implements OrderEvent
{
    public function __construct(public OrderId $id, public string $reason) {}

    public function orderId(): OrderId
    {
        return $this->id;
    }
}
