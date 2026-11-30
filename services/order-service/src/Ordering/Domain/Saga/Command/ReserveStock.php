<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga\Command;

use Ordering\Domain\OrderId;
use Ordering\Domain\OrderItem;

final readonly class ReserveStock implements SagaCommand
{
    /**
     * @param  list<OrderItem>  $items
     */
    public function __construct(public OrderId $id, public array $items) {}

    public function orderId(): OrderId
    {
        return $this->id;
    }
}
