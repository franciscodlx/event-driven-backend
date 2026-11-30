<?php

declare(strict_types=1);

namespace Ordering\Domain\Event;

use Ordering\Domain\OrderId;

interface OrderEvent
{
    public function orderId(): OrderId;
}
