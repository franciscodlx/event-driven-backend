<?php

declare(strict_types=1);

namespace Ordering\Domain\Saga\Command;

use Ordering\Domain\OrderId;

/**
 * Intent addressed to a saga participant. Translation to a wire message happens in the application layer.
 */
interface SagaCommand
{
    public function orderId(): OrderId;
}
