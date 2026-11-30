<?php

declare(strict_types=1);

namespace Ordering\Application\PlaceOrder;

/**
 * Remembers which order was created for each client-supplied Idempotency-Key.
 */
interface IdempotencyKeys
{
    public function find(string $key): ?IdempotentRequest;

    /**
     * @throws ConcurrentRequestWithSameKey when another request stored the key first
     */
    public function save(string $key, IdempotentRequest $request): void;
}
