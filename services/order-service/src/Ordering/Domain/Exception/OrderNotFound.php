<?php

declare(strict_types=1);

namespace Ordering\Domain\Exception;

use DomainException;
use Ordering\Domain\OrderId;

final class OrderNotFound extends DomainException
{
    public static function withId(OrderId $id): self
    {
        return new self(sprintf('Order %s not found', $id));
    }
}
