<?php

declare(strict_types=1);

namespace Ordering\Application\PlaceOrder;

/**
 * Input of the "place order" use case.
 */
final readonly class PlaceOrder
{
    /**
     * @param  list<array{sku: string, quantity: int, unitPriceCents: int}>  $items
     */
    public function __construct(
        public string $idempotencyKey,
        public string $customerId,
        public string $currency,
        public array $items,
    ) {}

    /**
     * Stable hash of the business content, used to detect a key reused with a different body.
     */
    public function fingerprint(): string
    {
        $items = $this->items;
        usort($items, static fn (array $a, array $b) => [$a['sku'], $a['quantity']] <=> [$b['sku'], $b['quantity']]);

        return hash('sha256', json_encode([
            'customerId' => $this->customerId,
            'currency' => $this->currency,
            'items' => array_map(static fn (array $i) => [$i['sku'], $i['quantity'], $i['unitPriceCents']], $items),
        ], JSON_THROW_ON_ERROR));
    }
}
