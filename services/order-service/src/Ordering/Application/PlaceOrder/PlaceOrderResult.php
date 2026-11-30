<?php

declare(strict_types=1);

namespace Ordering\Application\PlaceOrder;

final readonly class PlaceOrderResult
{
    public function __construct(
        public string $orderId,
        public bool $replayed,
    ) {}
}
