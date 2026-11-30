<?php

declare(strict_types=1);

namespace Ordering\Domain\Exception;

use DomainException;
use Ordering\Domain\OrderId;

final class SagaNotFound extends DomainException
{
    public static function forOrder(OrderId $id): self
    {
        return new self(sprintf('No saga found for order %s', $id));
    }
}
