<?php

declare(strict_types=1);

namespace Ordering\Domain\Exception;

use DomainException;
use Ordering\Domain\OrderId;
use Ordering\Domain\OrderStatus;

final class InvalidOrderTransition extends DomainException
{
    public static function between(OrderId $id, OrderStatus $from, OrderStatus $to): self
    {
        return new self(sprintf('Order %s cannot go from %s to %s', $id, $from->value, $to->value));
    }
}
