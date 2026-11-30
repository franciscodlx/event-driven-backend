<?php

declare(strict_types=1);

namespace Ordering\Application\PlaceOrder;

use RuntimeException;

/**
 * The client reused an Idempotency-Key with a different request body.
 */
final class IdempotencyKeyReused extends RuntimeException
{
    public static function forKey(string $key): self
    {
        return new self(sprintf('Idempotency-Key "%s" was already used with a different request body', $key));
    }
}
