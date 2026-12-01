<?php

declare(strict_types=1);

namespace Ordering\Application\Saga;

use Ordering\Domain\OrderStatus;

/**
 * Port for observing how sagas end (the business SLI of ADR-0011). Implementations must only record
 * once the surrounding transaction commits: a rolled-back attempt is retried and would count twice.
 */
interface SagaOutcomes
{
    public function orderSettled(OrderStatus $status, float $secondsSincePlaced): void;
}
