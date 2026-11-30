<?php

declare(strict_types=1);

namespace Ordering\Domain;

use InvalidArgumentException;

final readonly class OrderItem
{
    public function __construct(
        public string $sku,
        public int $quantity,
        public Money $unitPrice,
    ) {
        if (trim($sku) === '') {
            throw new InvalidArgumentException('SKU is required');
        }
        if ($quantity < 1) {
            throw new InvalidArgumentException(sprintf('Quantity for %s must be at least 1', $sku));
        }
    }

    public function total(): Money
    {
        return $this->unitPrice->multiply($this->quantity);
    }
}
