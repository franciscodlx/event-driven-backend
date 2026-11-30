<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga\Command;

use Ordering\Domain\Money;
use Ordering\Domain\OrderId;

final readonly class ProcessPayment implements SagaCommand
{
    public function __construct(public OrderId $id, public string $customerId, public Money $amount) {}

    public function orderId(): OrderId
    {
        return $this->id;
    }
}
