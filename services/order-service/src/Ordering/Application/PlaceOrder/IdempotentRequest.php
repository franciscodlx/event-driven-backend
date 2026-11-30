<?php

declare(strict_types=1);

namespace Ordering\Application\PlaceOrder;

final readonly class IdempotentRequest
{
    public function __construct(
        public string $fingerprint,
        public string $orderId,
    ) {}
}
