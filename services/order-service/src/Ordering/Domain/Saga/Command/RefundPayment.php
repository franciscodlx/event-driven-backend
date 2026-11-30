<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga\Command;

use Ordering\Domain\OrderId;

final readonly class RefundPayment implements SagaCommand
{
    public function __construct(public OrderId $id, public string $reason) {}

    public function orderId(): OrderId
    {
        return $this->id;
    }
}
